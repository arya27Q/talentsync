<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\StudentProfile;
use App\Services\MediaStorageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CloudinaryMediaStorageTest extends TestCase
{
    use RefreshDatabase;

    public function test_cloudinary_uploads_images_and_pdfs_with_signed_requests_and_streams_pdf_cleanly(): void
    {
        Storage::fake('public');

        config([
            'app.url' => 'https://talentsync-api-production.up.railway.app',
            'services.cloudinary.url' => 'cloudinary://demo_key:demo_secret@demo_cloud',
            'services.cloudinary.cloud_name' => null,
            'services.cloudinary.api_key' => null,
            'services.cloudinary.api_secret' => null,
            'services.cloudinary.folder_prefix' => 'talentsync',
        ]);

        Http::fake([
            'https://api.cloudinary.com/v1_1/demo_cloud/image/upload' => Http::response([
                'secure_url' => 'https://res.cloudinary.com/demo_cloud/image/upload/v1700000001/talentsync/student-avatars/avatar_abc.png',
                'public_id' => 'talentsync/student-avatars/avatar_abc',
            ], 200),
            'https://api.cloudinary.com/v1_1/demo_cloud/raw/upload' => Http::response([
                'secure_url' => 'https://res.cloudinary.com/demo_cloud/raw/upload/v1700000002/talentsync/mentor-cvs/cv_xyz.pdf',
                'public_id' => 'talentsync/mentor-cvs/cv_xyz.pdf',
            ], 200),
            'https://api.cloudinary.com/v1_1/demo_cloud/raw/download*' => Http::response(
                "%PDF-1.4\n%%EOF",
                200,
                ['Content-Type' => 'application/pdf'],
            ),
            'https://api.cloudinary.com/v1_1/demo_cloud/*/destroy' => Http::response([
                'result' => 'ok',
            ], 200),
        ]);

        Role::firstOrCreate(['name' => 'student'], ['description' => 'Student']);
        Role::firstOrCreate(['name' => 'mentor'], ['description' => 'Mentor']);

        // 1. Register student with avatar image (direct CDN) + KTM PDF (signed stream proxy)
        $avatarFile = UploadedFile::fake()->image('avatar.png', 200, 200);
        $ktmFile = UploadedFile::fake()->create('ktm.pdf', 120, 'application/pdf');
        $this->post('/api/auth/register', [
            'role' => 'student',
            'name' => 'Cloud Student',
            'email' => 'cloud.student@unesa.ac.id',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'university' => 'Universitas Negeri Surabaya',
            'major' => 'S1 Sistem Informasi',
            'student_id_number' => '24051214999',
            'avatar_file' => $avatarFile,
            'ktm_file' => $ktmFile,
        ], ['Accept' => 'application/json'])->assertCreated();

        $this->assertSame(
            'https://res.cloudinary.com/demo_cloud/image/upload/v1700000001/talentsync/student-avatars/avatar_abc.png',
            StudentProfile::where('student_id_number', '24051214999')->value('avatar_url'),
        );
        $this->assertStringContainsString(
            '/api/media/file?',
            (string) StudentProfile::where('student_id_number', '24051214999')->value('ktm_document_url'),
        );

        // 2. Register mentor with PDF CV -> uploaded to Cloudinary raw, served via signed /api/media/file
        $cvFile = UploadedFile::fake()->create('mentor-cv.pdf', 120, 'application/pdf');
        $mentorRes = $this->post('/api/auth/register-mentor', [
            'name' => 'Cloud Mentor',
            'email' => 'cloud.mentor@talentsync.id',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'title_headline' => 'Flutter Peer Mentor',
            'bio' => 'Berpengalaman membangun aplikasi mobile produksi.',
            'hourly_rate_tc' => 25,
            'portfolio_url' => 'https://github.com/cloudmentor',
            'cv_file' => $cvFile,
        ], ['Accept' => 'application/json'])->assertCreated();

        $cvUrl = (string) $mentorRes->json('data.cv_url');
        $this->assertStringContainsString('/api/media/file?', $cvUrl);

        // 3. Opening signed PDF URL streams PDF cleanly (HTTP 200 application/pdf); tampered signature is 403
        $query = parse_url($cvUrl, PHP_URL_QUERY);
        $this->get('/api/media/file?'.$query)
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        $this->get('/api/media/file?p=talentsync/mentor-cvs/cv_xyz.pdf&s=tampered_signature')
            ->assertStatus(403);

        // Confirm local public disk stayed 100% empty!
        $this->assertEmpty(Storage::disk('public')->allFiles());

        // 4. Delete both Cloudinary image & signed raw PDF URLs -> verify proper public_id formatting
        $service = app(MediaStorageService::class);
        $service->delete('https://res.cloudinary.com/demo_cloud/image/upload/v1700000001/talentsync/student-ktms/ktm_abc.png');
        $service->delete($cvUrl);

        Http::assertSent(fn (Request $req) => $req->url() === 'https://api.cloudinary.com/v1_1/demo_cloud/image/upload');
        Http::assertSent(fn (Request $req) => $req->url() === 'https://api.cloudinary.com/v1_1/demo_cloud/raw/upload');
        Http::assertSent(fn (Request $req) => $req->url() === 'https://api.cloudinary.com/v1_1/demo_cloud/image/destroy'
            && $req['public_id'] === 'talentsync/student-ktms/ktm_abc');
        Http::assertSent(fn (Request $req) => $req->url() === 'https://api.cloudinary.com/v1_1/demo_cloud/raw/destroy'
            && $req['public_id'] === 'talentsync/mentor-cvs/cv_xyz.pdf');
    }

    public function test_falls_back_to_public_disk_when_cloudinary_is_not_configured(): void
    {
        Storage::fake('public');

        config([
            'services.cloudinary.url' => null,
            'services.cloudinary.cloud_name' => null,
            'services.cloudinary.api_key' => null,
            'services.cloudinary.api_secret' => null,
        ]);

        $service = app(MediaStorageService::class);
        $this->assertFalse($service->isCloudinaryEnabled());

        $uploaded = $service->upload(UploadedFile::fake()->image('avatar.png'), 'student-avatars');
        Storage::disk('public')->assertExists($uploaded['path']);

        $service->delete($uploaded['url']);
        Storage::disk('public')->assertMissing($uploaded['path']);
    }
}
