<?php

namespace App\Http\Controllers\Api\Mentor;

use App\Http\Controllers\Controller;
use App\Http\Resources\MentoringPresenter;
use App\Models\MentorPremiumSubscription;
use App\Models\MentorProfile;
use App\Services\NotificationDispatcher;
use App\Services\PaymentSettlementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MentorPremiumSubscriptionController extends Controller
{
    public const PLAN_PRICE_IDR = 50000;

    public function __construct(
        private readonly PaymentSettlementService $settlement,
        private readonly NotificationDispatcher $notifications,
    ) {
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'payment_channel' => ['sometimes', 'string', 'in:qris_sandbox,va_bca,va_mandiri,gopay'],
            'payment_reference' => ['sometimes', 'nullable', 'string', 'max:80'],
            'settlement_status' => ['sometimes', 'nullable', 'string', 'max:30'],
        ]);

        $channel = $data['payment_channel'] ?? 'qris_sandbox';

        // Strict verification gate: premium is ONLY activated once payment settlement is confirmed.
        $verified = $this->settlement->verifySettlement(
            'TS-MP',
            self::PLAN_PRICE_IDR,
            $channel,
            $data['payment_reference'] ?? null,
            $data['settlement_status'] ?? 'settled',
        );

        $subscription = DB::transaction(function () use ($request, $verified) {
            $profile = MentorProfile::where('user_id', $request->user()->id)->lockForUpdate()->firstOrFail();
            abort_if(MentoringPresenter::isPremium($profile), 409, 'Paket Premium mentor masih aktif.');

            $startsAt = $verified['settled_at'];
            $expiresAt = $startsAt->copy()->addMonthNoOverflow();

            $record = MentorPremiumSubscription::create([
                'mentor_id' => $request->user()->id,
                'amount_idr' => self::PLAN_PRICE_IDR,
                'payment_status' => 'paid',
                'payment_reference' => $verified['reference'],
                'starts_at' => $startsAt,
                'expires_at' => $expiresAt,
                'processed_by' => null,
            ]);

            $profile->update([
                'is_premium' => true,
                'premium_expires_at' => $expiresAt,
            ]);

            return $record->fresh();
        }, 3);

        $this->notifications->send(
            $request->user(),
            'mentor_premium_activated',
            'Mentor Premium Aktif Otomatis!',
            "Pembayaran Rp50.000 ({$verified['channel']}) terverifikasi. Potongan cash-out kini 0% hingga {$subscription->expires_at->format('d M Y')}.",
            '/mentor/dashboard',
        );

        $this->settlement->recordSystemActivity(
            $request,
            $request->user(),
            'system_mentor_premium_activated',
            'mentor_premium_subscription',
            $subscription->id,
            "{$request->user()->name} · Mentor Premium (Rp50.000)",
            "Aktivasi otomatis setelah dana terverifikasi via {$verified['channel']} (Ref: {$subscription->payment_reference}). Berlaku s/d {$subscription->expires_at->format('d M Y')}.",
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Pembayaran terverifikasi! Paket Mentor Premium aktif otomatis dengan 0% potongan admin.',
            'data' => [
                'id' => $subscription->id,
                'amount_idr' => $subscription->amount_idr,
                'payment_status' => $subscription->payment_status,
                'payment_channel' => $verified['channel'],
                'payment_reference' => $subscription->payment_reference,
                'starts_at' => $subscription->starts_at?->toIso8601String(),
                'expires_at' => $subscription->expires_at?->toIso8601String(),
                'is_premium' => true,
            ],
        ], 201);
    }

    public function index(Request $request): JsonResponse
    {
        $subscriptions = MentorPremiumSubscription::where('mentor_id', $request->user()->id)
            ->latest()
            ->paginate(10);

        return response()->json(['status' => 'success', 'data' => $subscriptions]);
    }
}
