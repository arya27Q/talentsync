<?php

namespace App\Http\Controllers\Api\Shared;

use App\Http\Controllers\Controller;
use App\Services\MediaStorageService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class MediaProxyController extends Controller
{
    public function __construct(private readonly MediaStorageService $mediaStorage)
    {
    }

    /**
     * Stream a Cloudinary raw document (PDF/ZIP) using a server-signed URL.
     * Prevents Cloudinary Free-tier 401 ACL blocks on direct raw PDF delivery
     * while keeping CLOUDINARY_API_SECRET strictly server-side.
     */
    public function show(Request $request): Response
    {
        $publicId = (string) $request->query('p', '');
        $signature = (string) $request->query('s', '');

        abort_if($publicId === '' || $signature === '', 404);
        abort_unless($this->mediaStorage->verifySignedDocumentToken($publicId, $signature), 403, 'Tautan dokumen tidak valid.');

        $stream = $this->mediaStorage->fetchCloudinaryRawDocument($publicId);
        $filename = basename($publicId);

        return response($stream['body'], 200, [
            'Content-Type' => $stream['content_type'],
            'Content-Disposition' => 'inline; filename="'.str_replace('"', '', $filename).'"',
            'Cache-Control' => 'public, max-age=86400',
        ]);
    }
}
