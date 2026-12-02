<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Central media upload & cleanup service.
 *
 * When Cloudinary credentials are configured (via CLOUDINARY_URL or
 * CLOUDINARY_CLOUD_NAME + CLOUDINARY_API_KEY + CLOUDINARY_API_SECRET), all
 * images and PDF/ZIP documents are uploaded directly to Cloudinary using
 * signed REST API calls (zero paid packages). Images use direct Cloudinary
 * CDN URLs, while raw documents (PDF/ZIP) use a signed `/api/media/file`
 * proxy URL backed by Cloudinary's signed `raw/download` API so PDFs work
 * reliably even on Free-tier Cloudinary accounts without 401 ACL errors.
 */
class MediaStorageService
{
    private const IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp', 'gif'];

    /**
     * @return array{cloud_name: string, api_key: string, api_secret: string, folder_prefix: string}|null
     */
    public function cloudinaryConfig(): ?array
    {
        $cloudName = trim((string) config('services.cloudinary.cloud_name', ''));
        $apiKey = trim((string) config('services.cloudinary.api_key', ''));
        $apiSecret = trim((string) config('services.cloudinary.api_secret', ''));
        $url = trim((string) config('services.cloudinary.url', ''));

        if (($cloudName === '' || $apiKey === '' || $apiSecret === '') && $url !== '') {
            $parsed = parse_url($url);
            if (is_array($parsed) && ($parsed['scheme'] ?? '') === 'cloudinary') {
                $cloudName = $cloudName !== '' ? $cloudName : (string) ($parsed['host'] ?? '');
                $apiKey = $apiKey !== '' ? $apiKey : (string) ($parsed['user'] ?? '');
                $apiSecret = $apiSecret !== '' ? $apiSecret : (string) ($parsed['pass'] ?? '');
            }
        }

        if ($cloudName === '' || $apiKey === '' || $apiSecret === '') {
            return null;
        }

        $prefix = trim((string) config('services.cloudinary.folder_prefix', 'talentsync'), '/');

        return [
            'cloud_name' => $cloudName,
            'api_key' => $apiKey,
            'api_secret' => $apiSecret,
            'folder_prefix' => $prefix !== '' ? $prefix : 'talentsync',
        ];
    }

    public function isCloudinaryEnabled(): bool
    {
        return $this->cloudinaryConfig() !== null;
    }

    /**
     * Upload an image or document (PDF/ZIP/etc.) to Cloudinary or fallback public disk.
     *
     * @return array{url: string, path: string}
     */
    public function upload(UploadedFile $file, string $folder): array
    {
        $cleanFolder = trim($folder, '/');
        $cloud = $this->cloudinaryConfig();

        if ($cloud !== null) {
            return $this->uploadToCloudinary($file, $cleanFolder, $cloud);
        }

        $storedPath = $file->store($cleanFolder, 'public');
        /** @var \Illuminate\Filesystem\FilesystemAdapter $publicDisk */
        $publicDisk = Storage::disk('public');

        return [
            'url' => $publicDisk->url($storedPath),
            'path' => $storedPath,
        ];
    }

    /**
     * Best-effort deletion for either a Cloudinary URL, a signed `/api/media/file`
     * document URL, or a local public disk path/URL.
     */
    public function delete(?string $urlOrPath): void
    {
        if ($urlOrPath === null || trim($urlOrPath) === '') {
            return;
        }

        $trimmed = trim($urlOrPath);
        if (str_contains($trimmed, '/api/media/file')) {
            $query = parse_url($trimmed, PHP_URL_QUERY);
            if (is_string($query)) {
                parse_str($query, $params);
                $publicId = isset($params['p']) && is_string($params['p']) ? trim($params['p']) : '';
                if ($publicId !== '') {
                    $this->destroyCloudinaryAsset('raw', $publicId);
                }
            }

            return;
        }

        if (str_contains($trimmed, 'res.cloudinary.com/')) {
            $this->deleteFromCloudinaryUrl($trimmed);

            return;
        }

        $localPath = $this->extractPublicDiskPath($trimmed);
        if ($localPath !== null) {
            Storage::disk('public')->delete($localPath);
        }
    }

    public function buildSignedDocumentUrl(string $publicId): string
    {
        $sig = $this->signDocumentToken($publicId);
        $base = rtrim((string) config('app.url', ''), '/');
        $query = http_build_query(['p' => $publicId, 's' => $sig]);

        return ($base !== '' ? $base : '').'/api/media/file?'.$query;
    }

    public function verifySignedDocumentToken(string $publicId, string $signature): bool
    {
        if ($publicId === '' || $signature === '') {
            return false;
        }

        return hash_equals($this->signDocumentToken($publicId), $signature);
    }

    /**
     * Download a raw document (PDF/ZIP) from Cloudinary via the signed `raw/download` API.
     *
     * @return array{body: string, content_type: string}
     */
    public function fetchCloudinaryRawDocument(string $publicId): array
    {
        $cloud = $this->cloudinaryConfig();
        abort_if($cloud === null, 503, 'Penyimpanan Cloudinary belum dikonfigurasi.');

        $timestamp = time();
        $signature = sha1("public_id={$publicId}&timestamp={$timestamp}&type=upload{$cloud['api_secret']}");

        $response = Http::timeout(25)->get(
            "https://api.cloudinary.com/v1_1/{$cloud['cloud_name']}/raw/download",
            [
                'api_key' => $cloud['api_key'],
                'public_id' => $publicId,
                'signature' => $signature,
                'timestamp' => $timestamp,
                'type' => 'upload',
            ],
        );

        abort_unless($response->successful(), $response->status() === 404 ? 404 : 502, 'Dokumen tidak ditemukan di penyimpanan.');

        $contentType = $response->header('Content-Type') ?: $this->guessContentType($publicId);

        return [
            'body' => $response->body(),
            'content_type' => $contentType,
        ];
    }

    private function signDocumentToken(string $publicId): string
    {
        $key = (string) config('app.key', 'talentsync-media');

        return hash_hmac('sha256', $publicId, $key);
    }

    private function guessContentType(string $publicId): string
    {
        $ext = mb_strtolower(pathinfo($publicId, PATHINFO_EXTENSION));

        return match ($ext) {
            'pdf' => 'application/pdf',
            'zip' => 'application/zip',
            default => 'application/octet-stream',
        };
    }

    /**
     * @param  array{cloud_name: string, api_key: string, api_secret: string, folder_prefix: string}  $cloud
     * @return array{url: string, path: string}
     */
    private function uploadToCloudinary(UploadedFile $file, string $folder, array $cloud): array
    {
        $extension = mb_strtolower($file->getClientOriginalExtension() ?: (string) $file->guessExtension());
        $mime = mb_strtolower((string) $file->getMimeType());
        $isImage = in_array($extension, self::IMAGE_EXTENSIONS, true) || str_starts_with($mime, 'image/');
        $resourceType = $isImage ? 'image' : 'raw';

        $fullFolder = "{$cloud['folder_prefix']}/{$folder}";
        $timestamp = time();
        $signature = sha1("asset_folder={$fullFolder}&folder={$fullFolder}&timestamp={$timestamp}{$cloud['api_secret']}");
        $endpoint = "https://api.cloudinary.com/v1_1/{$cloud['cloud_name']}/{$resourceType}/upload";

        $contents = file_get_contents($file->getRealPath());
        abort_if($contents === false, 500, 'Gagal membaca berkas unggahan.');

        $filename = $file->getClientOriginalName() ?: ('upload.'.($extension ?: 'bin'));

        $response = Http::timeout(25)
            ->attach('file', $contents, $filename)
            ->post($endpoint, [
                'api_key' => $cloud['api_key'],
                'asset_folder' => $fullFolder,
                'folder' => $fullFolder,
                'timestamp' => $timestamp,
                'signature' => $signature,
            ]);

        if (! $response->successful()) {
            Log::warning('Cloudinary upload failed', [
                'status' => $response->status(),
                'body' => mb_substr($response->body(), 0, 500),
                'folder' => $fullFolder,
                'resource_type' => $resourceType,
            ]);
            abort(502, 'Gagal mengunggah berkas ke Cloudinary. Silakan coba lagi.');
        }

        $secureUrl = (string) ($response->json('secure_url') ?? '');
        $publicId = (string) ($response->json('public_id') ?? '');
        abort_if($secureUrl === '', 502, 'Cloudinary tidak mengembalikan tautan berkas yang valid.');

        if ($resourceType === 'raw' && $publicId !== '') {
            $proxyUrl = $this->buildSignedDocumentUrl($publicId);

            return [
                'url' => $proxyUrl,
                'path' => $proxyUrl,
            ];
        }

        return [
            'url' => $secureUrl,
            'path' => $secureUrl,
        ];
    }

    private function deleteFromCloudinaryUrl(string $url): void
    {
        $cloud = $this->cloudinaryConfig();
        if ($cloud === null) {
            return;
        }

        $parsedPath = parse_url($url, PHP_URL_PATH);
        if (! is_string($parsedPath)) {
            return;
        }

        // Matches /{cloud_name}/{resource_type}/upload/v12345/{public_id_with_ext}
        if (! preg_match('#^/'.preg_quote($cloud['cloud_name'], '#').'/(image|raw|video)/upload/(?:v\d+/)?(.+)$#', $parsedPath, $m)) {
            return;
        }

        $resourceType = $m[1];
        $publicId = urldecode($m[2]);

        // Cloudinary destroy expects public_id WITHOUT extension for image/video,
        // and WITH extension for raw documents (PDF/ZIP).
        if ($resourceType !== 'raw') {
            $publicId = preg_replace('/\.[^.\/]+$/', '', $publicId) ?? $publicId;
        }

        $this->destroyCloudinaryAsset($resourceType, $publicId);
    }

    private function destroyCloudinaryAsset(string $resourceType, string $publicId): void
    {
        $cloud = $this->cloudinaryConfig();
        if ($cloud === null || $publicId === '') {
            return;
        }

        $timestamp = time();
        $signature = sha1("public_id={$publicId}&timestamp={$timestamp}{$cloud['api_secret']}");

        try {
            Http::timeout(10)->asForm()->post(
                "https://api.cloudinary.com/v1_1/{$cloud['cloud_name']}/{$resourceType}/destroy",
                [
                    'public_id' => $publicId,
                    'api_key' => $cloud['api_key'],
                    'timestamp' => $timestamp,
                    'signature' => $signature,
                ],
            );
        } catch (\Throwable $e) {
            Log::warning('Cloudinary asset deletion failed', [
                'public_id' => $publicId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function extractPublicDiskPath(string $urlOrPath): ?string
    {
        if (! str_starts_with($urlOrPath, 'http://') && ! str_starts_with($urlOrPath, 'https://') && ! str_starts_with($urlOrPath, '/')) {
            return ltrim($urlOrPath, '/');
        }

        /** @var \Illuminate\Filesystem\FilesystemAdapter $publicDisk */
        $publicDisk = Storage::disk('public');
        $prefix = rtrim($publicDisk->url(''), '/').'/';
        if (str_starts_with($urlOrPath, $prefix)) {
            return ltrim(substr($urlOrPath, strlen($prefix)), '/');
        }

        $parsedPath = parse_url($urlOrPath, PHP_URL_PATH);
        if (is_string($parsedPath) && str_starts_with($parsedPath, '/storage/')) {
            return ltrim(substr($parsedPath, strlen('/storage/')), '/');
        }

        return null;
    }
}
