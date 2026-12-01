<?php

namespace Tests\Feature;

use App\Models\MentorProfile;
use App\Models\Role;
use App\Models\TimeCoinWallet;
use App\Models\UmkmProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PaymentSettlementTrialErrorTest extends TestCase
{
    use RefreshDatabase;

    private function createUserWithRole(string $roleName, string $email): User
    {
        $role = Role::firstOrCreate(
            ['name' => $roleName],
            ['description' => ucfirst($roleName)]
        );

        $user = User::factory()->create([
            'email' => $email,
            'role_id' => $role->id,
        ]);

        TimeCoinWallet::firstOrCreate(
            ['user_id' => $user->id],
            ['balance' => 100, 'locked_balance' => 0]
        );

        return $user;
    }

    public function test_unsettled_or_failed_payments_are_blocked_with_402_across_all_4_endpoints(): void
    {
        $student = $this->createUserWithRole('student', 'trial.student@talentsync.id');
        $msme = $this->createUserWithRole('msme', 'trial.msme@talentsync.id');
        UmkmProfile::create([
            'user_id' => $msme->id,
            'business_name' => 'Kopi Trial',
            'business_sector' => 'Kuliner',
            'address' => 'Surabaya',
            'city' => 'Surabaya',
            'is_verified' => true,
            'is_premium' => false,
        ]);

        $mentor = $this->createUserWithRole('mentor', 'trial.mentor@talentsync.id');
        MentorProfile::create([
            'user_id' => $mentor->id,
            'verification_status' => 'approved',
            'is_premium' => false,
        ]);

        foreach (['failed', 'expired', 'pending', 'cancelled'] as $badStatus) {
            $this->actingAs($student, 'sanctum')
                ->postJson('/api/wallet/top-up', [
                    'amount_tc' => 50,
                    'payment_channel' => 'qris_sandbox',
                    'settlement_status' => $badStatus,
                ])
                ->assertStatus(402)
                ->assertJsonPath('message', 'Pembayaran belum terkonfirmasi masuk. Layanan hanya diproses otomatis setelah dana diterima.');

            $this->actingAs($msme, 'sanctum')
                ->postJson('/api/msme/top-up', [
                    'amount_tc' => 50,
                    'payment_channel' => 'va_bca',
                    'settlement_status' => $badStatus,
                ])
                ->assertStatus(402);

            $this->actingAs($msme, 'sanctum')
                ->postJson('/api/msme/subscription', [
                    'plan_type' => 'monthly',
                    'payment_channel' => 'gopay',
                    'settlement_status' => $badStatus,
                ])
                ->assertStatus(402);

            $this->actingAs($mentor, 'sanctum')
                ->postJson('/api/mentoring/mentor/premium-subscriptions', [
                    'payment_channel' => 'va_mandiri',
                    'settlement_status' => $badStatus,
                ])
                ->assertStatus(402);
        }

        // Verify zero unintended balance or premium mutations occurred
        $this->assertSame(100, (int) TimeCoinWallet::where('user_id', $student->id)->value('balance'));
        $this->assertSame(100, (int) TimeCoinWallet::where('user_id', $msme->id)->value('balance'));
        $this->assertFalse((bool) UmkmProfile::where('user_id', $msme->id)->value('is_premium'));
        $this->assertFalse((bool) MentorProfile::where('user_id', $mentor->id)->value('is_premium'));
    }

    public function test_invalid_channels_amounts_double_activation_and_removed_legacy_routes(): void
    {
        $student = $this->createUserWithRole('student', 'edge.student@talentsync.id');
        $mentor = $this->createUserWithRole('mentor', 'edge.mentor@talentsync.id');
        $admin = $this->createUserWithRole('admin', 'edge.admin@talentsync.id');
        MentorProfile::create([
            'user_id' => $mentor->id,
            'verification_status' => 'approved',
            'is_premium' => false,
        ]);

        // 1. Top-up below minimum returns Indonesian 422 message
        $this->actingAs($student, 'sanctum')
            ->postJson('/api/wallet/top-up', [
                'amount_tc' => 5,
                'payment_channel' => 'qris_sandbox',
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.amount_tc.0', 'Minimal top-up adalah 10 TC (Rp10.000).');

        // 2. Invalid payment channel rejected with 422
        $this->actingAs($student, 'sanctum')
            ->postJson('/api/wallet/top-up', [
                'amount_tc' => 50,
                'payment_channel' => 'invalid_channel',
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.payment_channel.0', 'Metode pembayaran tidak dikenali oleh sistem.');

        // 3. Mentor premium succeeds first time, blocks duplicate while active (409)
        $this->actingAs($mentor, 'sanctum')
            ->postJson('/api/mentoring/mentor/premium-subscriptions', [
                'payment_channel' => 'qris_sandbox',
            ])
            ->assertCreated()
            ->assertJsonPath('data.is_premium', true);

        $this->actingAs($mentor, 'sanctum')
            ->postJson('/api/mentoring/mentor/premium-subscriptions', [
                'payment_channel' => 'va_bca',
            ])
            ->assertStatus(409);

        // 4. Legacy manual mentor-premium admin approval routes are cleanly removed (404)
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/admin/mentor-premium-subscriptions/pending')
            ->assertStatus(404);

        $this->actingAs($admin, 'sanctum')
            ->patchJson('/api/admin/mentor-premium-subscriptions/1', ['payment_status' => 'paid'])
            ->assertStatus(404);
    }
}
