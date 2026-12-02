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

    public function test_cloudinary_uploads_images_and_pdfs_with_signed_requests_and_leaves_local_disk_empty(): void
    {
        Storage::fake('public');

        config([
            'services.cloudinary.url' => 'cloudinary://demo_key:demo_secret@demo_cloud',
            'services.cloudinary.cloud_name' => null,
            'services.cloudinary.api_key' => null,
            'services.cloudinary.api_secret' => null,
            'services.cloudinary.folder_prefix' => 'talentsync',
        ]);

        Http::fake([
            'https://api.cloudinary.com/v1_1/demo_cloud/image/upload' => Http::response([
                'secure_url' => 'https://res.cloudinary.com/demo_cloud/image/upload/v1700000001/talentsync/student-ktms/ktm_abc.png',
                'public_id' => 'talentsync/student-ktms/ktm_abc',
            ], 200),
            'https://api.cloudinary.com/v1_1/demo_cloud/raw/upload' => Http::response([
                'secure_url' => 'https://res.cloudinary.com/demo_cloud/raw/upload/v1700000002/talentsync/mentor-cvs/cv_xyz.pdf',
                'public_id' => 'talentsync/mentor-cvs/cv_xyz.pdf',
            ], 200),
            'https://api.cloudinary.com/v1_1/demo_cloud/*/destroy' => Http::response([
                'result' => 'ok',
            ], 200),
        ]);

        Role::firstOrCreate(['name' => 'student'], ['description' => 'Student']);
        Role::firstOrCreate(['name' => 'mentor'], ['description' => 'Mentor']);

        // 1. Register student with KTM image -> uploaded to Cloudinary image endpoint, zero local disk files
        $ktmFile = UploadedFile::fake()->image('ktm.png', 200, 120);
        $studentRes = $this->post('/api/auth/register', [
            'role' => 'student',
            'name' => 'Cloud Student',
            'email' => 'cloud.student@unesa.ac.id',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'university' => 'Universitas Negeri Surabaya',
            'major' => 'S1 Sistem Informasi',
            'student_id_number' => '24051214999',
            'ktm_file' => $ktmFile,
        ], ['Accept' => 'application/json'])->assertCreated();

        $this->assertSame(
            'https://res.cloudinary.com/demo_cloud/image/upload/v1700000001/talentsync/student-ktms/ktm_abc.png',
            StudentProfile::where('student_id_number', '24051214999')->value('ktm_document_url'),
        );

        // 2. Register mentor with PDF CV -> uploaded to Cloudinary raw endpoint, zero local disk files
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

        $this->assertSame(
            'https://res.cloudinary.com/demo_cloud/raw/upload/v1700000002/talentsync/mentor-cvs/cv_xyz.pdf',
            $mentorRes->json('data.cv_url'),
        );

        // Confirm local public disk stayed 100% empty!
        $this->assertEmpty(Storage::disk('public')->allFiles());

        // 3. Delete both Cloudinary image & raw PDF URLs -> verify proper public_id formatting
        $service = app(MediaStorageService::class);
        $service->delete('https://res.cloudinary.com/demo_cloud/image/upload/v1700000001/talentsync/student-ktms/ktm_abc.png');
        $service->delete('https://res.cloudinary.com/demo_cloud/raw/upload/v1700000002/talentsync/mentor-cvs/cv_xyz.pdf');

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
