<?php

namespace Tests\Feature;

use App\Models\AdminAuditLog;
use App\Models\PasswordResetRequest;
use App\Models\Project;
use App\Models\Role;
use App\Models\StudentProfile;
use App\Models\TimeCoinWallet;
use App\Models\UmkmProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class PasswordResetAndPdfOnlyTest extends TestCase
{
    use RefreshDatabase;

    private function seedRoles(): array
    {
        return [
            'student' => Role::firstOrCreate(['name' => 'student'], ['description' => 'Student']),
            'msme' => Role::firstOrCreate(['name' => 'msme'], ['description' => 'MSME']),
            'mentor' => Role::firstOrCreate(['name' => 'mentor'], ['description' => 'Mentor']),
            'admin' => Role::firstOrCreate(['name' => 'admin'], ['description' => 'Admin']),
        ];
    }

    public function test_full_admin_code_password_reset_lifecycle_and_token_revocation(): void
    {
        $roles = $this->seedRoles();

        $student = User::create([
            'name' => 'Budi Mahasiswa',
            'email' => 'budi.reset@unesa.ac.id',
            'password' => 'OldPass123!',
            'role_id' => $roles['student']->id,
        ]);
        $student->roles()->attach($roles['student']->id);
        StudentProfile::create([
            'user_id' => $student->id,
            'university' => 'UNESA',
            'major' => 'Sistem Informasi',
            'student_id_number' => '24051214999',
            'ktm_verification_status' => 'approved',
        ]);
        TimeCoinWallet::create(['user_id' => $student->id, 'balance' => 100, 'locked_balance' => 0]);

        $oldToken = $student->createToken('old-device')->plainTextToken;

        $admin = User::create([
            'name' => 'Admin TalentSync',
            'email' => 'admin.reset@talentsync.id',
            'password' => 'AdminPass123!',
            'role_id' => $roles['admin']->id,
        ]);
        $admin->roles()->attach($roles['admin']->id);

        // 1. Student requests reset using NIM
        $reqRes = $this->postJson('/api/auth/password-reset/request', [
            'identifier' => '24051214999',
            'role' => 'student',
            'reason' => 'Lupa kata sandi setelah ganti HP',
        ]);
        $reqRes->assertStatus(201)->assertJsonPath('data.status', 'pending');
        $ticketId = $reqRes->json('data.request_id');

        // Duplicate submit reuses same pending ticket
        $dupRes = $this->postJson('/api/auth/password-reset/request', [
            'identifier' => 'budi.reset@unesa.ac.id',
            'role' => 'student',
        ]);
        $dupRes->assertStatus(200)->assertJsonPath('data.request_id', $ticketId);

        // 2. Non-admin forbidden
        $this->withToken($oldToken)
            ->getJson('/api/admin/password-reset-requests')
            ->assertStatus(403);

        Auth::forgetGuards();

        // 3. Admin lists requests and issues 6-digit code
        $adminToken = $admin->createToken('admin-web')->plainTextToken;
        $listRes = $this->withToken($adminToken)->getJson('/api/admin/password-reset-requests');
        $listRes->assertStatus(200)->assertJsonPath('data.summary.pending', 1);

        $issueRes = $this->withToken($adminToken)
            ->postJson("/api/admin/password-reset-requests/{$ticketId}/issue-code");
        $issueRes->assertStatus(200)->assertJsonPath('data.status', 'code_issued');
        $code = $issueRes->json('data.code');
        $this->assertMatchesRegularExpression('/^\d{6}$/', (string) $code);

        // 4. Wrong code rejected
        $wrongCode = $code === '000000' ? '111111' : '000000';
        $this->postJson('/api/auth/password-reset/confirm', [
            'identifier' => '24051214999',
            'role' => 'student',
            'code' => $wrongCode,
            'password' => 'NewPass123!',
            'password_confirmation' => 'NewPass123!',
        ])->assertStatus(422);

        // 5. Correct code updates password & revokes old token
        $this->postJson('/api/auth/password-reset/confirm', [
            'identifier' => '24051214999',
            'role' => 'student',
            'code' => $code,
            'password' => 'NewPass123!',
            'password_confirmation' => 'NewPass123!',
        ])->assertStatus(200);

        $student->refresh();
        $this->assertTrue(Hash::check('NewPass123!', $student->password));
        $this->assertSame(0, $student->tokens()->count());

        $ticket = PasswordResetRequest::findOrFail($ticketId);
        $this->assertSame('completed', $ticket->status);
        $this->assertNull($ticket->code_hash);
        $this->assertNull($ticket->code_encrypted);

        // 6. Code cannot be reused
        $this->postJson('/api/auth/password-reset/confirm', [
            'identifier' => '24051214999',
            'role' => 'student',
            'code' => $code,
            'password' => 'AnotherPass123!',
            'password_confirmation' => 'AnotherPass123!',
        ])->assertStatus(422);

        // 7. Audit logs recorded
        $this->assertTrue(
            AdminAuditLog::where('action', 'admin_password_reset_code_issued')->exists()
        );
        $this->assertTrue(
            AdminAuditLog::where('action', 'system_password_reset_completed')->exists()
        );
    }

    public function test_ktm_cv_and_duration_label_enforce_pdf_only_and_length_limits(): void
    {
        $roles = $this->seedRoles();

        // 1. Register rejects non-PDF KTM (image/csv/doc)
        $fakeJpg = UploadedFile::fake()->image('ktm.jpg');
        $this->post('/api/auth/register', [
            'name' => 'Siti Test',
            'email' => 'siti.pdf@unesa.ac.id',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'role' => 'student',
            'university' => 'UNESA',
            'major' => 'SI',
            'student_id_number' => '24051214888',
            'ktm_file' => $fakeJpg,
        ], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonValidationErrors(['ktm_file']);

        // Register accepts real PDF KTM + PNG avatar
        $fakePdf = UploadedFile::fake()->create('ktm.pdf', 120, 'application/pdf');
        $fakeAvatar = UploadedFile::fake()->image('avatar.png');
        $regRes = $this->post('/api/auth/register', [
            'name' => 'Siti Test',
            'email' => 'siti.pdf@unesa.ac.id',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'role' => 'student',
            'university' => 'UNESA',
            'major' => 'SI',
            'student_id_number' => '24051214888',
            'ktm_file' => $fakePdf,
            'avatar_file' => $fakeAvatar,
        ], ['Accept' => 'application/json']);
        $regRes->assertStatus(201);
        $studentToken = $regRes->json('data.token');

        // 2. MSME project rejects duration_label > 24 chars
        $msme = User::create([
            'name' => 'Toko Uji',
            'email' => 'toko.uji@talentsync.id',
            'password' => 'Password123!',
            'role_id' => $roles['msme']->id,
        ]);
        $msme->roles()->attach($roles['msme']->id);
        UmkmProfile::create([
            'user_id' => $msme->id,
            'business_name' => 'Toko Uji',
            'business_sector' => 'Kuliner',
            'address' => 'Surabaya',
            'is_verified' => true,
        ]);
        TimeCoinWallet::create(['user_id' => $msme->id, 'balance' => 500, 'locked_balance' => 0]);
        $msmeToken = $msme->createToken('msme')->plainTextToken;

        $this->withToken($msmeToken)->postJson('/api/msme/projects', [
            'title' => 'Laporan Data Usaha',
            'category' => 'Data & Administrasi',
            'reward_tc' => 100,
            'duration_label' => '14 Hari -hhhhhhhhhhhhhhhhhhhhhhh',
            'description' => 'Membuat laporan penjualan bulanan toko.',
        ])->assertStatus(422)->assertJsonValidationErrors(['duration_label']);

        $projectRes = $this->withToken($msmeToken)->postJson('/api/msme/projects', [
            'title' => 'Laporan Data Usaha',
            'category' => 'Data & Administrasi',
            'reward_tc' => 100,
            'duration_label' => '14 Hari (2 Minggu)',
            'description' => 'Membuat laporan penjualan bulanan toko.',
        ]);
        $projectRes->assertStatus(201);
        $projectId = $projectRes->json('data.id');

        Auth::forgetGuards();

        // 3. Apply project rejects DOCX / CSV / JPG CV, accepts PDF
        $fakeDocx = UploadedFile::fake()->create('cv.docx', 50, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document');
        $this->withToken($studentToken)->post("/api/projects/{$projectId}/apply", [
            'cover_letter' => 'Saya siap mengerjakan proyek ini dengan tepat waktu dan teliti.',
            'linkedin_url' => 'https://linkedin.com/in/siti-test',
            'cv_file' => $fakeDocx,
            'commitment_accepted' => 1,
        ], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonValidationErrors(['cv_file']);

        $validCvPdf = UploadedFile::fake()->create('cv.pdf', 100, 'application/pdf');
        $this->withToken($studentToken)->post("/api/projects/{$projectId}/apply", [
            'cover_letter' => 'Saya siap mengerjakan proyek ini dengan tepat waktu dan teliti.',
            'linkedin_url' => 'https://linkedin.com/in/siti-test',
            'cv_file' => $validCvPdf,
            'commitment_accepted' => 1,
        ], ['Accept' => 'application/json'])->assertStatus(201);
    }
}
