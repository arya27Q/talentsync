<?php

namespace Tests\Feature;

use App\Models\CashOutRequest;
use App\Models\MentoringClass;
use App\Models\MentoringEnrollment;
use App\Models\MentorProfile;
use App\Models\Portfolio;
use App\Models\Project;
use App\Models\ProjectMilestone;
use App\Models\Role;
use App\Models\StudentCertificate;
use App\Models\StudentProfile;
use App\Models\TimeCoinWallet;
use App\Models\UmkmProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PreHostingEndToEndAndSecurityTest extends TestCase
{
    use RefreshDatabase;

    private function createAccount(string $roleName, array $overrides = []): User
    {
        $role = Role::firstOrCreate(['name' => $roleName], ['description' => ucfirst($roleName)]);
        $user = User::factory()->create([
            'role_id' => $role->id,
            ...$overrides,
        ]);
        $user->roles()->syncWithoutDetaching([$role->id]);

        if ($roleName === 'student') {
            StudentProfile::firstOrCreate(
                ['user_id' => $user->id],
                [
                    'university' => 'Universitas Negeri Surabaya',
                    'major' => 'S1 Sistem Informasi',
                    'student_id_number' => '24051214'.str_pad((string) $user->id, 3, '0', STR_PAD_LEFT),
                    'ktm_verification_status' => 'approved',
                ],
            );
        } elseif ($roleName === 'msme') {
            UmkmProfile::firstOrCreate(
                ['user_id' => $user->id],
                [
                    'business_name' => 'UMKM '.$user->name,
                    'business_sector' => 'Kuliner',
                    'address' => 'Jl. Ketintang Surabaya',
                    'city' => 'Surabaya',
                    'is_verified' => true,
                ],
            );
        } elseif ($roleName === 'mentor') {
            MentorProfile::firstOrCreate(
                ['user_id' => $user->id],
                [
                    'title_headline' => 'Peer Mentor Flutter & Laravel',
                    'bio' => 'Siap membimbing mahasiswa mengerjakan proyek UMKM.',
                    'hourly_rate_tc' => 40,
                    'verification_status' => 'approved',
                    'is_premium' => false,
                ],
            );
        }

        TimeCoinWallet::firstOrCreate(
            ['user_id' => $user->id],
            ['balance' => 0, 'locked_balance' => 0],
        );

        return $user->fresh(['roleRecord', 'roles', 'studentProfile', 'umkmProfile', 'mentorProfile']);
    }

    public function test_complete_triangle_ecosystem_lifecycle_msme_student_mentor_admin(): void
    {
        $admin = $this->createAccount('admin', ['email' => 'admin.e2e@talentsync.id']);
        $msme = $this->createAccount('msme', ['email' => 'umkm.e2e@talentsync.id']);
        $student = $this->createAccount('student', ['email' => 'mhs.e2e@mhs.unesa.ac.id']);
        $mentor = $this->createAccount('mentor', ['email' => 'mentor.e2e@talentsync.id']);

        $student->studentProfile->update(['student_id_number' => '24051214777']);

        // 1. Login checks (MSME by email, Student by NIM)
        $this->postJson('/api/auth/login', [
            'email' => $msme->email,
            'password' => 'password',
        ])->assertOk()->assertJsonPath('data.user.role', 'msme');

        $this->postJson('/api/auth/login', [
            'identifier' => '24051214777',
            'password' => 'password',
        ])->assertOk()->assertJsonPath('data.user.role', 'student');

        // 2. MSME tops up 200 TC & posts a 150 TC custom project (3 milestones: 45, 60, 45)
        $this->actingAs($msme, 'sanctum')
            ->postJson('/api/msme/top-up', ['amount_tc' => 200, 'payment_channel' => 'qris_sandbox'])
            ->assertCreated()
            ->assertJsonPath('data.balance_tc', 200);

        $projectId = (int) $this->actingAs($msme, 'sanctum')
            ->postJson('/api/msme/projects', [
                'title' => 'Aplikasi Katalog & Order Kedai Kopi',
                'category' => 'Mobile Dev',
                'reward_tc' => 150,
                'description' => 'Membuat aplikasi pemesanan menu berbasis Flutter dengan integrasi API.',
                'deliverables_checklist' => ['Wireframe UI', 'Aplikasi Flutter', 'Dokumentasi'],
            ])
            ->assertCreated()
            ->json('data.id');

        $milestones = ProjectMilestone::where('project_id', $projectId)->orderBy('step_order')->get();
        $this->assertCount(3, $milestones);
        $this->assertSame(150, (int) $milestones->sum('reward_tc'));

        // 3. Student explores projects & applies with external LinkedIn + CV URL
        $this->actingAs($student, 'sanctum')
            ->getJson('/api/projects?search=Katalog')
            ->assertOk()
            ->assertJsonPath('data.0.id', $projectId);

        $appId = (int) $this->actingAs($student, 'sanctum')
            ->postJson("/api/projects/{$projectId}/apply", [
                'cover_letter' => 'Saya berpengalaman membangun aplikasi Flutter dan siap menyelesaikan tepat waktu.',
                'linkedin_url' => 'https://linkedin.com/in/student-e2e',
                'cv_url' => 'https://drive.google.com/file/d/cv-student-e2e/view',
                'commitment_accepted' => true,
            ])
            ->assertCreated()
            ->json('data.id');

        // 4. MSME accepts applicant -> Smart Escrow locks 150 TC
        $this->actingAs($msme, 'sanctum')
            ->postJson("/api/msme/applications/{$appId}/accept")
            ->assertOk()
            ->assertJsonPath('data.escrow_locked_tc', 150)
            ->assertJsonPath('data.balance_tc', 50)
            ->assertJsonPath('data.locked_balance_tc', 150);

        // 5. Student & MSME collaborate in workspace (Kanban + Chat)
        $this->actingAs($student, 'sanctum')
            ->postJson("/api/projects/{$projectId}/tasks", [
                'title' => 'Integrasi halaman menu katalog',
                'status' => 'in_progress',
            ])
            ->assertCreated();

        $this->actingAs($student, 'sanctum')
            ->postJson("/api/projects/{$projectId}/messages", [
                'message' => 'Halo kak, progres tahap 1 sudah saya mulai hari ini.',
            ])
            ->assertCreated();

        $this->actingAs($msme, 'sanctum')
            ->postJson("/api/projects/{$projectId}/messages", [
                'message' => 'Siap, kabari jika butuh foto produk tambahan ya.',
                'student_id' => $student->id,
            ])
            ->assertCreated();

        // 6. Milestone 1 revision loop + full 3-stage approval -> escrow releases 150 TC to Student
        $this->actingAs($student, 'sanctum')
            ->postJson("/api/milestones/{$milestones[0]->id}/submissions", [
                'submission_format' => 'link',
                'deliverable_url' => 'https://figma.com/file/wireframe-v1',
                'submission_notes' => 'Draft wireframe awal untuk direview.',
            ])
            ->assertCreated();

        $this->actingAs($msme, 'sanctum')
            ->postJson("/api/msme/milestones/{$milestones[0]->id}/revision", [
                'revision_notes' => 'Mohon tambahkan halaman keranjang dan tombol catatan pesanan.',
                'recommend_mentor_consultation' => true,
            ])
            ->assertOk();

        $this->actingAs($student, 'sanctum')
            ->postJson("/api/milestones/{$milestones[0]->id}/submissions", [
                'submission_format' => 'link',
                'deliverable_url' => 'https://figma.com/file/wireframe-v2',
                'submission_notes' => 'Revisi keranjang sudah ditambahkan.',
            ])
            ->assertCreated();

        $this->actingAs($msme, 'sanctum')
            ->postJson("/api/msme/milestones/{$milestones[0]->id}/approve")
            ->assertOk()
            ->assertJsonPath('data.is_project_completed', false);

        foreach ([$milestones[1], $milestones[2]] as $m) {
            $this->actingAs($student, 'sanctum')
                ->postJson("/api/milestones/{$m->id}/submissions", [
                    'submission_format' => 'link',
                    'deliverable_url' => "https://github.com/student/kopi-stage-{$m->step_order}",
                    'submission_notes' => "Deliverable tahap {$m->step_order} selesai.",
                ])
                ->assertCreated();

            $this->actingAs($msme, 'sanctum')
                ->postJson("/api/msme/milestones/{$m->id}/approve", [
                    'rating' => 5,
                    'review_text' => 'Hasil rapi dan komunikatif.',
                ])
                ->assertOk();
        }

        $this->assertSame('completed', Project::findOrFail($projectId)->status);
        $this->assertSame(150, (int) TimeCoinWallet::where('user_id', $student->id)->value('balance'));
        $this->assertSame(0, (int) TimeCoinWallet::where('user_id', $msme->id)->value('locked_balance'));
        $this->assertSame(1, Portfolio::where('student_id', $student->id)->where('project_id', $projectId)->count());
        $this->assertSame(1, StudentCertificate::where('student_id', $student->id)->where('source_type', 'project')->count());

        // 7. Peer Mentor creates a multi-day class (80 TC) & Student books using earned TC
        $classId = (int) $this->actingAs($mentor, 'sanctum')
            ->postJson('/api/mentoring/mentor/classes', [
                'topic' => 'Arsitektur Clean Flutter & State Management',
                'description' => 'Pendampingan 4 hari menyusun kode Flutter siap produksi.',
                'scheduled_time' => now()->addDay()->toIso8601String(),
                'duration_minutes' => 90,
                'duration_days' => 4,
                'price_tc' => 80,
                'capacity' => 3,
                'meeting_link' => 'https://meet.google.com/ts-e2e-demo',
            ])
            ->assertCreated()
            ->json('data.id');

        $enrollmentId = (int) $this->actingAs($student, 'sanctum')
            ->postJson("/api/mentoring/classes/{$classId}/book", [
                'topic_focus' => 'Review struktur project UMKM',
                'student_notes' => 'Ingin memperdalam testing dan arsitektur API.',
            ])
            ->assertCreated()
            ->json('data.enrollment_id');

        $this->assertSame(70, (int) TimeCoinWallet::where('user_id', $student->id)->value('balance'));
        $this->assertSame(80, (int) TimeCoinWallet::where('user_id', $student->id)->value('locked_balance'));

        // Mentor accepts & exchanges messages
        $this->actingAs($mentor, 'sanctum')
            ->patchJson("/api/mentoring/enrollments/{$enrollmentId}/decision", ['decision' => 'accepted'])
            ->assertOk();

        $this->actingAs($student, 'sanctum')
            ->postJson("/api/mentoring/enrollments/{$enrollmentId}/messages", [
                'message' => 'Halo kak mentor, saya sudah siapkan repo untuk dibahas.',
            ])
            ->assertCreated();

        $this->actingAs($mentor, 'sanctum')
            ->postJson("/api/mentoring/enrollments/{$enrollmentId}/messages", [
                'message' => 'Mantap, kita bedah di sesi nanti ya.',
            ])
            ->assertCreated();

        // Simulate session window finished -> attendance -> assessment -> student confirms -> mentor endorses
        MentoringClass::whereKey($classId)->update(['scheduled_time' => now()->subHours(3)]);

        $this->actingAs($mentor, 'sanctum')
            ->patchJson("/api/mentoring/enrollments/{$enrollmentId}/attendance", ['status' => 'attended'])
            ->assertOk();

        $this->actingAs($mentor, 'sanctum')
            ->postJson("/api/mentoring/enrollments/{$enrollmentId}/assessment", [
                'score' => 92,
                'mentor_feedback' => 'Pemahaman arsitektur sangat baik dan siap proyek industri.',
            ])
            ->assertOk();

        $this->actingAs($student, 'sanctum')
            ->postJson("/api/mentoring/enrollments/{$enrollmentId}/confirm-completion", [
                'rating' => 5,
                'review_text' => 'Penjelasan sangat runtut dan langsung bisa dipraktikkan.',
            ])
            ->assertOk();

        $this->assertSame(0, (int) TimeCoinWallet::where('user_id', $student->id)->value('locked_balance'));
        $this->assertSame(80, (int) TimeCoinWallet::where('user_id', $mentor->id)->value('balance'));

        $this->actingAs($mentor, 'sanctum')
            ->postJson("/api/mentoring/enrollments/{$enrollmentId}/endorse", [
                'endorsement_notes' => 'Direkomendasikan untuk menangani proyek UMKM berskala menengah.',
            ])
            ->assertOk();

        // 8. Cash-Out requests (Student 0% fee, non-premium Mentor 10% fee) & Admin Web resolution
        $studentCashOutId = (int) $this->actingAs($student, 'sanctum')
            ->postJson('/api/wallet/cash-out', [
                'amount_tc' => 50,
                'bank_name' => 'BCA',
                'account_number' => '1234567890',
                'account_holder_name' => $student->name,
            ])
            ->assertCreated()
            ->assertJsonPath('data.admin_fee_idr', 0)
            ->assertJsonPath('data.disbursed_amount_idr', 50000)
            ->json('data.id');

        $mentorCashOutId = (int) $this->actingAs($mentor, 'sanctum')
            ->postJson('/api/wallet/cash-out', [
                'amount_tc' => 80,
                'bank_name' => 'Mandiri',
                'account_number' => '9876543210',
                'account_holder_name' => $mentor->name,
            ])
            ->assertCreated()
            ->assertJsonPath('data.admin_fee_idr', 8000)
            ->assertJsonPath('data.disbursed_amount_idr', 72000)
            ->json('data.id');

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/admin/cash-outs/pending')
            ->assertOk()
            ->assertJsonCount(2, 'data.data');

        // Admin approves student cash-out and rejects mentor cash-out (verifies refund!)
        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/wallet/cash-outs/{$studentCashOutId}", ['status' => 'completed'])
            ->assertOk()
            ->assertJsonPath('data.status', 'completed');

        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/wallet/cash-outs/{$mentorCashOutId}", ['status' => 'failed'])
            ->assertOk()
            ->assertJsonPath('data.status', 'failed');

        // Final balance reconciliation across entire ecosystem
        $this->assertSame(20, (int) TimeCoinWallet::where('user_id', $student->id)->value('balance'));
        $this->assertSame(80, (int) TimeCoinWallet::where('user_id', $mentor->id)->value('balance'));
        $this->assertSame(50, (int) TimeCoinWallet::where('user_id', $msme->id)->value('balance'));

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/admin/dashboard')
            ->assertOk()
            ->assertJsonPath('data.economy.total_circulating_tc', 150)
            ->assertJsonPath('data.economy.total_locked_escrow_tc', 0)
            ->assertJsonPath('data.queues.pending_cash_outs', 0);
    }

    public function test_security_idor_and_cross_role_authorization_are_blocked(): void
    {
        $msmeA = $this->createAccount('msme');
        $msmeB = $this->createAccount('msme');
        $studentA = $this->createAccount('student');
        $studentB = $this->createAccount('student');
        $mentor = $this->createAccount('mentor');

        TimeCoinWallet::where('user_id', $msmeA->id)->update(['balance' => 300]);
        TimeCoinWallet::where('user_id', $studentA->id)->update(['balance' => 200]);

        // Public registration MUST reject admin role
        $this->postJson('/api/auth/register', [
            'name' => 'Fake Admin',
            'email' => 'fakeadmin@talentsync.id',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'role' => 'admin',
        ])->assertStatus(422);

        // Non-admin users blocked from admin endpoints
        foreach ([$studentA, $msmeA, $mentor] as $actor) {
            $this->actingAs($actor, 'sanctum')->getJson('/api/admin/dashboard')->assertForbidden();
            $this->actingAs($actor, 'sanctum')->getJson('/api/admin/export/users')->assertForbidden();
        }

        // Create MSME A project + accept Student A
        $projectId = (int) $this->actingAs($msmeA, 'sanctum')
            ->postJson('/api/msme/projects', [
                'title' => 'Website Profil UMKM A',
                'category' => 'Web Dev',
                'reward_tc' => 100,
                'description' => 'Membuat landing page bisnis UMKM A.',
            ])
            ->assertCreated()
            ->json('data.id');

        $appId = (int) $this->actingAs($studentA, 'sanctum')
            ->postJson("/api/projects/{$projectId}/apply", [
                'cover_letter' => 'Saya siap membangun website profil UMKM A dengan baik.',
                'linkedin_url' => 'https://linkedin.com/in/student-a',
                'cv_url' => 'https://example.com/cv-student-a.pdf',
                'commitment_accepted' => true,
            ])
            ->assertCreated()
            ->json('data.id');

        // MSME B cannot view/update/delete MSME A's project or accept MSME A's applicants
        $this->actingAs($msmeB, 'sanctum')->getJson("/api/msme/projects/{$projectId}")->assertForbidden();
        $this->actingAs($msmeB, 'sanctum')->putJson("/api/msme/projects/{$projectId}", ['title' => 'Hacked'])->assertForbidden();
        $this->actingAs($msmeB, 'sanctum')->deleteJson("/api/msme/projects/{$projectId}")->assertForbidden();
        $this->actingAs($msmeB, 'sanctum')->postJson("/api/msme/applications/{$appId}/accept")->assertForbidden();

        // MSME A accepts Student A
        $this->actingAs($msmeA, 'sanctum')->postJson("/api/msme/applications/{$appId}/accept")->assertOk();
        $milestone = ProjectMilestone::where('project_id', $projectId)->orderBy('step_order')->firstOrFail();

        // Student A creates a task -> Student B cannot view workspace, modify task, or submit milestone
        $taskId = (int) $this->actingAs($studentA, 'sanctum')
            ->postJson("/api/projects/{$projectId}/tasks", ['title' => 'Setup repo'])
            ->assertCreated()
            ->json('data.id');

        $this->actingAs($studentB, 'sanctum')->getJson("/api/projects/{$projectId}/tasks")->assertForbidden();
        $this->actingAs($studentB, 'sanctum')->patchJson("/api/tasks/{$taskId}", ['status' => 'done'])->assertForbidden();
        $this->actingAs($studentB, 'sanctum')->deleteJson("/api/tasks/{$taskId}")->assertForbidden();
        $this->actingAs($studentB, 'sanctum')->postJson("/api/milestones/{$milestone->id}/submissions", [
            'submission_notes' => 'Unauthorized submission attempt',
        ])->assertForbidden();

        // Student B (not involved in project) cannot file dispute on MSME A's project
        $this->actingAs($studentB, 'sanctum')->postJson('/api/disputes', [
            'reference_type' => 'project',
            'reference_id' => $projectId,
            'category' => 'Escrow',
            'description' => 'Mencoba melaporkan proyek milik orang lain tanpa keterlibatan.',
        ])->assertForbidden();

        // Mentoring enrollment IDOR: Student B cannot read/post messages on Student A's booking
        $class = MentoringClass::create([
            'mentor_id' => $mentor->id,
            'topic' => 'Private Coaching',
            'description' => 'Sesi privat',
            'scheduled_time' => now()->addDays(2),
            'duration_minutes' => 60,
            'duration_days' => 2,
            'price_tc' => 40,
            'capacity' => 2,
            'status' => 'open',
        ]);
        $enrollmentId = (int) $this->actingAs($studentA, 'sanctum')
            ->postJson("/api/mentoring/classes/{$class->id}/book", [])
            ->assertCreated()
            ->json('data.enrollment_id');

        $this->actingAs($studentB, 'sanctum')->getJson("/api/mentoring/enrollments/{$enrollmentId}")->assertForbidden();
        $this->actingAs($studentB, 'sanctum')->getJson("/api/mentoring/enrollments/{$enrollmentId}/messages")->assertForbidden();
        $this->actingAs($studentB, 'sanctum')->postJson("/api/mentoring/enrollments/{$enrollmentId}/messages", [
            'message' => 'Menyusup chat sesi orang lain',
        ])->assertForbidden();
    }

    public function test_security_hardening_wildcard_login_escrow_tamper_csv_injection_uploads_suspension_and_force_logout(): void
    {
        Storage::fake('public');

        $admin = $this->createAccount('admin', ['email' => 'admin.sec@talentsync.id']);
        $msme = $this->createAccount('msme');
        $student = $this->createAccount('student', ['name' => "=cmd|' /C calc'!A0"]);
        $mentor = $this->createAccount('mentor');

        TimeCoinWallet::where('user_id', $msme->id)->update(['balance' => 300]);
        TimeCoinWallet::where('user_id', $mentor->id)->update(['balance' => 100]);

        // 1. Wildcard LIKE login injection MUST fail cleanly (cannot match admin/any user)
        $this->postJson('/api/auth/login', ['identifier' => '%', 'password' => 'password'])->assertStatus(422);
        $this->postJson('/api/auth/login', ['identifier' => '_%', 'password' => 'password'])->assertStatus(422);

        // 2. Post-escrow reward_tc & status tampering MUST be rejected
        $projectId = (int) $this->actingAs($msme, 'sanctum')
            ->postJson('/api/msme/projects', [
                'title' => 'Toko Online UMKM',
                'category' => 'Web Dev',
                'reward_tc' => 120,
                'description' => 'Membangun toko online responsif.',
            ])
            ->assertCreated()
            ->json('data.id');

        $appId = (int) $this->actingAs($student, 'sanctum')
            ->postJson("/api/projects/{$projectId}/apply", [
                'cover_letter' => 'Siap mengerjakan toko online dengan standar tinggi.',
                'linkedin_url' => 'https://linkedin.com/in/sec-student',
                'cv_url' => 'https://example.com/cv-sec.pdf',
                'commitment_accepted' => true,
            ])
            ->assertCreated()
            ->json('data.id');

        $this->actingAs($msme, 'sanctum')->postJson("/api/msme/applications/{$appId}/accept")->assertOk();

        // Attempt to slash reward_tc to 5 TC or force status to completed after escrow lock
        $this->actingAs($msme, 'sanctum')
            ->putJson("/api/msme/projects/{$projectId}", ['reward_tc' => 5])
            ->assertStatus(409);

        $this->actingAs($msme, 'sanctum')
            ->putJson("/api/msme/projects/{$projectId}", ['status' => 'completed'])
            ->assertStatus(422);

        $this->assertSame(120, (int) Project::findOrFail($projectId)->reward_tc);

        // 3. Negative / invalid financial payloads rejected
        $this->actingAs($student, 'sanctum')->postJson('/api/wallet/cash-out', [
            'amount_tc' => -50,
            'bank_name' => 'BCA',
            'account_number' => '111',
            'account_holder_name' => 'Test',
        ])->assertStatus(422);

        $this->actingAs($student, 'sanctum')->postJson('/api/wallet/transfer', [
            'recipient_identifier' => $msme->email,
            'amount_tc' => 0,
        ])->assertStatus(422);

        // 4. CSV Formula Injection sanitized in Admin Export
        $csvRes = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/admin/export/users')
            ->assertOk();
        $csvContent = (string) $csvRes->json('data.csv');
        $this->assertStringContainsString("'=cmd|' /C calc'!A0", $csvContent);

        // 5. Executable / disallowed file upload rejected on registration
        $this->post('/api/auth/register', [
            'name' => 'Uploader Test',
            'email' => 'uploader.bad@mhs.unesa.ac.id',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'role' => 'student',
            'university' => 'UNESA',
            'major' => 'SI',
            'student_id_number' => '24051214998',
            'ktm_file' => UploadedFile::fake()->create('shell.php', 10, 'application/x-httpd-php'),
        ], ['Accept' => 'application/json'])->assertStatus(422);

        // 6. Mentor with pending_transfer cash-out CANNOT delete account
        $this->actingAs($mentor, 'sanctum')->postJson('/api/wallet/cash-out', [
            'amount_tc' => 50,
            'bank_name' => 'BRI',
            'account_number' => '555444333',
            'account_holder_name' => $mentor->name,
        ])->assertCreated();

        $this->actingAs($mentor, 'sanctum')
            ->deleteJson('/api/mentoring/mentor/account')
            ->assertStatus(409);

        // 7. Real Bearer token revocation via Force Logout returns 401
        $plainToken = $student->createToken('android-real-device')->plainTextToken;
        $this->withHeader('Authorization', "Bearer {$plainToken}")
            ->getJson('/api/auth/me')
            ->assertOk();

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/admin/users/{$student->id}/force-logout")
            ->assertOk();

        // Reset auth guard cache to verify real DB token check rejects revoked token with 401
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', "Bearer {$plainToken}")
            ->getJson('/api/auth/me')
            ->assertUnauthorized();

        // 8. Defense-in-depth: Suspended user holding a token is blocked across all shared routes, but can still logout
        $freshToken = $student->createToken('android-before-suspend')->plainTextToken;
        $student->update([
            'suspended_at' => now(),
            'suspended_reason' => 'Pelanggaran aturan keamanan',
        ]);

        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', "Bearer {$freshToken}")
            ->getJson('/api/auth/me')
            ->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', "Bearer {$freshToken}")
            ->getJson('/api/projects')
            ->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', "Bearer {$freshToken}")
            ->getJson('/api/mentoring/mentors')
            ->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', "Bearer {$freshToken}")
            ->postJson('/api/auth/logout')
            ->assertOk();

        // 9. Brute-force throttle + Railway reverse-proxy (X-Forwarded-For) IP isolation test
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();

        for ($i = 0; $i < 5; $i++) {
            $this->withHeaders(['X-Forwarded-For' => '198.51.100.42'])
                ->postJson('/api/auth/login', [
                    'email' => 'nonexistent.brute@talentsync.id',
                    'password' => 'wrongpass',
                ])
                ->assertStatus(422);
        }

        // 6th attempt from same forwarded IP MUST be throttled (429)
        $this->withHeaders(['X-Forwarded-For' => '198.51.100.42'])
            ->postJson('/api/auth/login', [
                'email' => 'nonexistent.brute@talentsync.id',
                'password' => 'wrongpass',
            ])
            ->assertStatus(429);

        // Different user behind Railway proxy (different X-Forwarded-For) MUST NOT be locked out!
        $this->withHeaders(['X-Forwarded-For' => '203.0.113.77'])
            ->postJson('/api/auth/login', [
                'email' => 'other.user@talentsync.id',
                'password' => 'wrongpass',
            ])
            ->assertStatus(422);
    }
}
