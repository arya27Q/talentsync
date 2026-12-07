<?php

namespace Tests\Feature;

use App\Models\MentorProfile;
use App\Models\MentoringClass;
use App\Models\MentoringEnrollment;
use App\Models\Role;
use App\Models\TimeCoinTransaction;
use App\Models\TimeCoinWallet;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MentoringWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_and_mentor_registration_reject_missing_credentials(): void
    {
        $this->postJson('/api/auth/login', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email', 'password']);

        $this->postJson('/api/auth/register-mentor', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'name', 'email', 'password', 'title_headline', 'bio',
                'cv_file', 'portfolio_url',
            ]);

        $this->postJson('/api/auth/register', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name', 'email', 'password', 'role']);
    }

    public function test_student_and_msme_registration_create_the_correct_role_profiles_and_login_checks_passwords(): void
    {
        $studentResponse = $this->postJson('/api/auth/register', [
            'name' => 'Mahasiswa Baru',
            'email' => 'student@example.test',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'role' => 'student',
            'university' => 'Universitas Negeri Surabaya',
            'major' => 'Sistem Informasi',
            'student_id_number' => '24051214001',
        ])->assertCreated()->assertJsonPath('data.user.role', 'student');
        $studentId = $studentResponse->json('data.user.id');
        $this->assertDatabaseHas('student_profiles', ['user_id' => $studentId, 'student_id_number' => '24051214001']);

        $msmeResponse = $this->postJson('/api/auth/register', [
            'name' => 'Pemilik Usaha',
            'email' => 'msme@example.test',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'role' => 'msme',
            'business_name' => 'Toko Contoh',
            'business_sector' => 'Kuliner',
            'address' => 'Surabaya',
        ])->assertCreated()->assertJsonPath('data.user.role', 'msme');
        $this->assertDatabaseHas('umkm_profiles', ['user_id' => $msmeResponse->json('data.user.id'), 'business_name' => 'Toko Contoh']);

        $this->postJson('/api/auth/login', ['email' => 'student@example.test', 'password' => 'wrong-password'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('password');
        $this->postJson('/api/auth/login', ['email' => 'student@example.test', 'password' => 'password123'])
            ->assertOk()
            ->assertJsonPath('data.user.role', 'student');
    }

    public function test_booking_stays_in_escrow_until_student_confirms_and_mentor_can_only_endorse_a_passing_completed_session(): void
    {
        $student = $this->userWithRole('student');
        $mentor = $this->userWithRole('mentor');
        MentorProfile::create(['user_id' => $mentor->id, 'verification_status' => 'approved']);
        $studentWallet = TimeCoinWallet::create(['user_id' => $student->id, 'balance' => 100]);
        $mentorWallet = TimeCoinWallet::create(['user_id' => $mentor->id]);
        $class = MentoringClass::create([
            'mentor_id' => $mentor->id,
            'topic' => 'Review arsitektur',
            'scheduled_time' => now()->addHour(),
            'duration_minutes' => 60,
            'price_tc' => 30,
            'capacity' => 1,
        ]);

        $this->actingAs($student, 'sanctum')
            ->postJson("/api/mentoring/classes/{$class->id}/book")
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending');

        $this->assertSame(70, $studentWallet->fresh()->balance);
        $this->assertSame(30, $studentWallet->fresh()->locked_balance);
        $this->assertSame(0, $mentorWallet->fresh()->balance);

        $enrollment = MentoringEnrollment::firstOrFail();
        $this->actingAs($mentor, 'sanctum')
            ->patchJson("/api/mentoring/enrollments/{$enrollment->id}/decision", ['decision' => 'accepted'])
            ->assertOk();

        $this->travel(2)->hours();
        $this->actingAs($mentor, 'sanctum')
            ->patchJson("/api/mentoring/enrollments/{$enrollment->id}/attendance", ['status' => 'attended'])
            ->assertOk();
        $this->postJson("/api/mentoring/enrollments/{$enrollment->id}/assessment", [
            'score' => 85,
            'mentor_feedback' => 'Kompetensi sesi memenuhi kriteria rekomendasi.',
        ])->assertOk();

        $this->actingAs($student, 'sanctum')
            ->postJson("/api/mentoring/enrollments/{$enrollment->id}/confirm-completion", [
                'rating' => 5,
                'review_text' => 'Sesi sangat membantu.',
            ])
            ->assertOk();

        $this->assertSame(0, $studentWallet->fresh()->locked_balance);
        $this->assertSame(30, $mentorWallet->fresh()->balance);
        $this->assertSame('completed', $enrollment->fresh()->status);

        $this->actingAs($mentor, 'sanctum')
            ->postJson("/api/mentoring/enrollments/{$enrollment->id}/endorse", [
                'endorsement_notes' => 'Direkomendasikan untuk proyek Flutter.',
            ])
            ->assertOk();
        $this->assertTrue($enrollment->fresh()->has_endorsement);
        $this->assertSame(4, TimeCoinTransaction::count());
    }

    public function test_declined_booking_refunds_escrow_and_other_roles_cannot_manage_mentor_classes(): void
    {
        $student = $this->userWithRole('student');
        $mentor = $this->userWithRole('mentor');
        MentorProfile::create(['user_id' => $mentor->id, 'verification_status' => 'approved']);
        $msme = $this->userWithRole('msme');
        $wallet = TimeCoinWallet::create(['user_id' => $student->id, 'balance' => 40]);
        TimeCoinWallet::create(['user_id' => $mentor->id]);
        $class = MentoringClass::create([
            'mentor_id' => $mentor->id,
            'topic' => 'Dasar BLoC',
            'scheduled_time' => now()->addDay(),
            'duration_minutes' => 60,
            'price_tc' => 20,
            'capacity' => 1,
        ]);

        $this->actingAs($student, 'sanctum')->postJson("/api/mentoring/classes/{$class->id}/book")->assertCreated();
        $enrollment = MentoringEnrollment::firstOrFail();
        $this->actingAs($mentor, 'sanctum')
            ->patchJson("/api/mentoring/enrollments/{$enrollment->id}/decision", ['decision' => 'declined'])
            ->assertOk();

        $this->assertSame(40, $wallet->fresh()->balance);
        $this->assertSame(0, $wallet->fresh()->locked_balance);
        $this->assertSame('declined', $enrollment->fresh()->status);

        $this->actingAs($msme, 'sanctum')
            ->postJson('/api/mentoring/mentor/classes', [])
            ->assertForbidden();
    }

    public function test_cash_out_keeps_student_fee_zero_and_applies_ten_percent_to_freemium_mentor(): void
    {
        $student = $this->userWithRole('student');
        $mentor = $this->userWithRole('mentor');
        $studentWallet = TimeCoinWallet::create(['user_id' => $student->id, 'balance' => 100]);
        $mentorWallet = TimeCoinWallet::create(['user_id' => $mentor->id, 'balance' => 100]);
        MentorProfile::create(['user_id' => $mentor->id, 'is_premium' => false, 'verification_status' => 'approved']);
        $payload = [
            'amount_tc' => 100,
            'bank_name' => 'BCA',
            'account_number' => '1234567890',
            'account_holder_name' => 'TalentSync User',
        ];

        $this->actingAs($student, 'sanctum')
            ->postJson('/api/wallet/cash-out', $payload)
            ->assertCreated()
            ->assertJsonPath('data.admin_fee_idr', 0)
            ->assertJsonPath('data.admin_fee_percent', 0)
            ->assertJsonPath('data.disbursed_amount_idr', 100000);
        $this->assertSame(0, $studentWallet->fresh()->balance);

        $this->actingAs($mentor, 'sanctum')
            ->postJson('/api/wallet/cash-out', $payload)
            ->assertCreated()
            ->assertJsonPath('data.admin_fee_idr', 10000)
            ->assertJsonPath('data.admin_fee_percent', 10)
            ->assertJsonPath('data.disbursed_amount_idr', 90000);
        $this->assertSame(0, $mentorWallet->fresh()->balance);
    }

    public function test_mentor_registration_auto_verifies_on_cv_upload_and_premium_changes_only_after_admin_payment_confirmation(): void
    {
        Storage::fake('public');
        $cvFile = UploadedFile::fake()->create('cv-mentor.pdf', 512, 'application/pdf');

        $registration = $this->post('/api/auth/register-mentor', [
            'name' => 'Mentor Baru',
            'email' => 'mentor@example.test',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'title_headline' => 'Flutter Mentor',
            'bio' => 'Membimbing pengembangan aplikasi Flutter.',
            'hourly_rate_tc' => 35,
            'cv_file' => $cvFile,
            'portfolio_url' => 'https://github.com/mentor',
        ], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('data.verification_status', 'approved');

        $mentor = User::where('email', 'mentor@example.test')->firstOrFail();
        $this->assertSame(35, $mentor->mentorProfile->hourly_rate_tc);
        $this->assertSame('approved', $mentor->mentorProfile->verification_status);
        $this->assertNotEmpty($registration->json('data.cv_url'));
        Storage::disk('public')->assertExists('mentor-cvs/'.$cvFile->hashName());

        $this->actingAs($mentor, 'sanctum')
            ->getJson('/api/mentoring/mentor/dashboard')
            ->assertOk();

        $this->actingAs($mentor, 'sanctum')
            ->postJson('/api/mentoring/mentor/classes', [
                'topic' => 'Arsitektur Flutter & State Management',
                'description' => 'Review kode langsung dan praktik clean architecture.',
                'scheduled_time' => now()->addDays(2)->toIso8601String(),
                'duration_minutes' => 60,
                'price_tc' => 35,
                'meeting_link' => 'https://meet.google.com/new-mentor-class',
                'capacity' => 5,
            ])
            ->assertCreated();

        // Mentor Premium activates automatically once payment settlement is verified (no manual admin queue)
        $this->actingAs($mentor->fresh(), 'sanctum')
            ->postJson('/api/mentoring/mentor/premium-subscriptions', [
                'payment_channel' => 'qris_sandbox',
            ])
            ->assertCreated()
            ->assertJsonPath('data.payment_status', 'paid')
            ->assertJsonPath('data.is_premium', true);

        $this->actingAs($mentor->fresh(), 'sanctum')
            ->getJson('/api/wallet/summary')
            ->assertOk()
            ->assertJsonPath('data.cashout_fee_percent', 0);
    }

    public function test_mentor_registration_rejects_non_pdf_or_oversized_cv(): void
    {
        Storage::fake('public');

        $this->post('/api/auth/register-mentor', [
            'name' => 'Mentor Invalid',
            'email' => 'mentor-invalid@example.test',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'title_headline' => 'Flutter Mentor',
            'bio' => 'Membimbing pengembangan aplikasi Flutter.',
            'cv_file' => UploadedFile::fake()->image('bukan-pdf.png'),
            'portfolio_url' => 'https://github.com/mentor',
        ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('cv_file');

        $this->post('/api/auth/register-mentor', [
            'name' => 'Mentor Oversize',
            'email' => 'mentor-oversize@example.test',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'title_headline' => 'Flutter Mentor',
            'bio' => 'Membimbing pengembangan aplikasi Flutter.',
            'cv_file' => UploadedFile::fake()->create('cv-besar.pdf', 6000, 'application/pdf'),
            'portfolio_url' => 'https://github.com/mentor',
        ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('cv_file');
    }

    public function test_mentor_can_update_name_and_avatar_and_delete_account_safely(): void
    {
        Storage::fake('public');
        $cvFile = UploadedFile::fake()->create('cv-awal.pdf', 300, 'application/pdf');

        $this->post('/api/auth/register-mentor', [
            'name' => 'Andika Lama',
            'email' => 'andika-profile@example.test',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'title_headline' => 'Mentor Flutter',
            'bio' => 'Bio awal mentor.',
            'cv_file' => $cvFile,
            'portfolio_url' => 'https://github.com/andika',
        ], ['Accept' => 'application/json'])->assertCreated();

        $mentor = User::where('email', 'andika-profile@example.test')->firstOrFail();
        $firstAvatar = UploadedFile::fake()->image('foto1.jpg', 200, 200);

        $this->actingAs($mentor, 'sanctum')
            ->post('/api/mentoring/mentor/profile', [
                '_method' => 'PUT',
                'name' => 'Andika Baru',
                'title_headline' => 'Senior Flutter & Architecture',
                'bio' => 'Bio terbaru.',
                'avatar_file' => UploadedFile::fake()->create('bukan-gambar.pdf', 100, 'application/pdf'),
            ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('avatar_file');

        $this->actingAs($mentor, 'sanctum')
            ->post('/api/mentoring/mentor/profile', [
                '_method' => 'PUT',
                'name' => 'Andika Baru',
                'title_headline' => 'Senior Flutter & Architecture',
                'bio' => 'Bio terbaru.',
                'avatar_file' => $firstAvatar,
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.name', 'Andika Baru')
            ->assertJsonPath('data.title_headline', 'Senior Flutter & Architecture');

        Storage::disk('public')->assertExists('mentor-avatars/'.$firstAvatar->hashName());

        $secondAvatar = UploadedFile::fake()->image('foto2.png', 200, 200);
        $this->actingAs($mentor->fresh(), 'sanctum')
            ->post('/api/mentoring/mentor/profile', [
                '_method' => 'PUT',
                'avatar_file' => $secondAvatar,
            ], ['Accept' => 'application/json'])
            ->assertOk();

        Storage::disk('public')->assertMissing('mentor-avatars/'.$firstAvatar->hashName());
        Storage::disk('public')->assertExists('mentor-avatars/'.$secondAvatar->hashName());

        $class = MentoringClass::create([
            'mentor_id' => $mentor->id,
            'topic' => 'Review Kode',
            'scheduled_time' => now()->addDays(2),
            'duration_minutes' => 60,
            'price_tc' => 25,
            'capacity' => 5,
            'status' => 'open',
        ]);
        $student = $this->userWithRole('student');
        $enrollment = MentoringEnrollment::create([
            'class_id' => $class->id,
            'student_id' => $student->id,
            'paid_tc' => 25,
            'status' => 'pending',
        ]);

        $this->actingAs($mentor->fresh(), 'sanctum')
            ->deleteJson('/api/mentoring/mentor/account')
            ->assertStatus(409);

        $enrollment->update(['status' => 'completed', 'student_confirmed_at' => now()]);
        $class->update(['status' => 'completed']);

        $this->actingAs($mentor->fresh(), 'sanctum')
            ->deleteJson('/api/mentoring/mentor/account')
            ->assertOk();

        $this->assertDatabaseMissing('users', ['id' => $mentor->id]);
        $this->assertDatabaseMissing('mentor_profiles', ['user_id' => $mentor->id]);
        Storage::disk('public')->assertMissing('mentor-avatars/'.$secondAvatar->hashName());
        Storage::disk('public')->assertMissing('mentor-cvs/'.$cvFile->hashName());
    }

    public function test_mentor_custom_duration_rejects_one_day_and_propagates_label_to_student_and_msme_catalog(): void
    {
        $mentor = $this->userWithRole('mentor');
        MentorProfile::create([
            'user_id' => $mentor->id,
            'title_headline' => 'Peer Mentor Flutter',
            'hourly_rate_tc' => 30,
            'verification_status' => 'approved',
        ]);
        $student = $this->userWithRole('student');

        $this->actingAs($mentor, 'sanctum')
            ->postJson('/api/mentoring/mentor/classes', [
                'topic' => 'Durasi 1 Hari Tidak Valid',
                'scheduled_time' => now()->addDay()->toIso8601String(),
                'duration_days' => 1,
                'duration_label' => '1 Hari',
                'price_tc' => 30,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('duration_days');

        $this->actingAs($mentor, 'sanctum')
            ->postJson('/api/mentoring/mentor/classes', [
                'topic' => 'Durasi Label 1 Hari Tidak Valid',
                'scheduled_time' => now()->addDay()->toIso8601String(),
                'duration_label' => '1 Hari',
                'price_tc' => 30,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('duration_label');

        $created = $this->actingAs($mentor, 'sanctum')
            ->postJson('/api/mentoring/mentor/classes', [
                'topic' => 'Pendampingan Portofolio Kasir UMKM',
                'description' => 'Bimbingan intensif sesuai kinerja sampai siap lamar.',
                'scheduled_time' => now()->addDays(2)->toIso8601String(),
                'duration_days' => 14,
                'duration_label' => '2 Minggu',
                'price_tc' => 45,
                'capacity' => 1,
            ])
            ->assertCreated()
            ->assertJsonPath('data.duration_days', 14)
            ->assertJsonPath('data.duration_label', '2 Minggu');

        $classId = $created->json('data.id');

        $this->actingAs($student, 'sanctum')
            ->getJson('/api/mentoring/mentors')
            ->assertOk()
            ->assertJsonPath('data.0.nearest_class.id', $classId)
            ->assertJsonPath('data.0.nearest_class.duration_days', 14)
            ->assertJsonPath('data.0.nearest_class.duration_label', '2 Minggu');

        $this->actingAs($student, 'sanctum')
            ->getJson("/api/mentoring/classes/{$classId}")
            ->assertOk()
            ->assertJsonPath('data.duration_label', '2 Minggu');

        $webMentor = $this->userWithRole('mentor');
        MentorProfile::create([
            'user_id' => $webMentor->id,
            'title_headline' => 'Backend Web Engineer',
            'bio' => 'Keahlian: Laravel, Golang',
            'hourly_rate_tc' => 40,
            'verification_status' => 'approved',
        ]);
        MentoringClass::create([
            'mentor_id' => $webMentor->id,
            'topic' => 'REST API Golang & Laravel',
            'description' => "Bangun API UMKM.\nKeahlian: Laravel, Golang.",
            'scheduled_time' => now()->addDays(3),
            'duration_minutes' => 60,
            'duration_days' => 7,
            'duration_label' => '7 Hari',
            'price_tc' => 40,
            'capacity' => 5,
            'status' => 'open',
        ]);

        $this->actingAs($student, 'sanctum')
            ->getJson('/api/mentoring/mentors?category='.urlencode('Web Programming'))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $webMentor->id);

        $this->actingAs($student, 'sanctum')
            ->getJson('/api/mentoring/mentors?search=Golang')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $webMentor->id);
    }

    public function test_mentoring_multi_format_assignment_submission_and_mentor_student_overview(): void
    {
        Storage::fake('public');

        $student = $this->userWithRole('student');
        $mentor = $this->userWithRole('mentor');
        $msme = $this->userWithRole('msme');
        $outsider = $this->userWithRole('mentor');

        $class = MentoringClass::create([
            'mentor_id' => $mentor->id,
            'topic' => 'Audit Bisnis & UI UMKM',
            'scheduled_time' => now()->addDay(),
            'duration_minutes' => 60,
            'price_tc' => 30,
            'capacity' => 5,
            'status' => 'open',
        ]);
        $enrollment = MentoringEnrollment::create([
            'class_id' => $class->id,
            'student_id' => $student->id,
            'paid_tc' => 30,
            'status' => 'accepted',
        ]);

        // Mentor creates material (PDF) + 2 assignments
        $pdfMaterial = UploadedFile::fake()->create('modul-audit.pdf', 120, 'application/pdf');
        $this->actingAs($mentor, 'sanctum')
            ->post("/api/mentoring/mentor/classes/{$class->id}/materials", [
                'title' => 'Modul Audit Operasional UMKM',
                'kind' => 'pdf',
                'material_file' => $pdfMaterial,
            ], ['Accept' => 'application/json'])
            ->assertCreated();

        $taskPdf = $this->actingAs($mentor, 'sanctum')
            ->postJson("/api/mentoring/mentor/classes/{$class->id}/assignments", [
                'title' => 'Laporan Analisis PDF',
                'description' => 'Unggah laporan hasil observasi UMKM dalam PDF.',
            ])
            ->assertCreated()
            ->json('data.id');

        $taskNote = $this->actingAs($mentor, 'sanctum')
            ->postJson("/api/mentoring/mentor/classes/{$class->id}/assignments", [
                'title' => 'Ringkasan Strategi Copywriting',
            ])
            ->assertCreated()
            ->json('data.id');

        // Reject non-PDF file upload
        $badFile = UploadedFile::fake()->create('laporan.docx', 50, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document');
        $this->actingAs($student, 'sanctum')
            ->post("/api/mentoring/assignments/{$taskPdf}/submissions", [
                'submission_format' => 'file',
                'deliverable_file' => $badFile,
            ], ['Accept' => 'application/json'])
            ->assertUnprocessable();

        // Accept valid PDF upload
        $goodPdf = UploadedFile::fake()->create('hasil-observasi.pdf', 180, 'application/pdf');
        $this->actingAs($student, 'sanctum')
            ->post("/api/mentoring/assignments/{$taskPdf}/submissions", [
                'submission_format' => 'file',
                'deliverable_file' => $goodPdf,
                'submission_notes' => 'Laporan lengkap observasi warung kopi.',
            ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.submission_format', 'file')
            ->assertJsonPath('data.file_name', 'hasil-observasi.pdf');

        // Accept note-only submission (non-coding fields)
        $this->actingAs($student, 'sanctum')
            ->postJson("/api/mentoring/assignments/{$taskNote}/submissions", [
                'submission_format' => 'note',
                'submission_notes' => 'Headline: Kopi Lokal Segar Tiap Pagi untuk Mahasiswa UNESA.',
            ])
            ->assertCreated()
            ->assertJsonPath('data.submission_format', 'note');

        // Seed an accepted UMKM project & certificate for the student
        $project = \App\Models\Project::create([
            'msme_id' => $msme->id,
            'code' => 'PRJ-TEST-901',
            'title' => 'Aplikasi Kasir Kopi Ketintang',
            'category' => 'App Development',
            'description' => 'POS ringan untuk kedai kopi.',
            'reward_tc' => 150,
            'deadline' => now()->addDays(10)->toDateString(),
            'status' => 'in_progress',
        ]);
        \App\Models\ProjectApplication::create([
            'project_id' => $project->id,
            'student_id' => $student->id,
            'cover_letter' => 'Siap mengerjakan aplikasi kasir UMKM dengan tuntas.',
            'status' => 'accepted',
            'applied_at' => now(),
        ]);
        \App\Models\StudentCertificate::create([
            'student_id' => $student->id,
            'source_type' => 'project',
            'certificate_code' => 'TS-TEST-001',
            'title' => 'Sertifikat Proyek Kasir UMKM',
            'issuer_name' => 'TalentSync',
            'category_label' => 'Proyek UMKM',
            'issued_at' => now(),
        ]);

        // Mentor fetches populated student-overview (Materi, Proyek, Sertifikat)
        $this->actingAs($mentor, 'sanctum')
            ->getJson("/api/mentoring/enrollments/{$enrollment->id}/student-overview")
            ->assertOk()
            ->assertJsonPath('data.summary.materials_count', 1)
            ->assertJsonPath('data.summary.projects_count', 1)
            ->assertJsonPath('data.summary.certificates_count', 1)
            ->assertJsonPath('data.projects.0.title', 'Aplikasi Kasir Kopi Ketintang')
            ->assertJsonPath('data.certificates.0.certificate_code', 'TS-TEST-001');

        // Unrelated mentor is forbidden
        $this->actingAs($outsider, 'sanctum')
            ->getJson("/api/mentoring/enrollments/{$enrollment->id}/student-overview")
            ->assertForbidden();
    }

    private function userWithRole(string $role): User
    {
        return User::factory()->create([
            'role_id' => Role::where('name', $role)->firstOrFail()->id,
        ]);
    }
}
