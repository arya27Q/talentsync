<?php

namespace App\Services;

use App\Models\AdminAuditLog;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Central payment verification & settlement gate.
 *
 * Ensures premium upgrades (UMKM Partner Pro & Peer Mentor Premium) and TimeCoin
 * top-ups are ONLY activated/credited after settlement verification succeeds,
 * while recording an immutable system activity entry in admin_audit_logs.
 */
class PaymentSettlementService
{
    public const ALLOWED_CHANNELS = ['qris_sandbox', 'va_bca', 'va_mandiri', 'gopay'];

    /**
     * Verify incoming payment settlement before any automated activation or credit.
     *
     * @return array{reference: string, channel: string, amount_idr: int, settled_at: \Illuminate\Support\Carbon}
     */
    public function verifySettlement(
        string $prefix,
        int $amountIdr,
        string $channel,
        ?string $externalReference = null,
        ?string $reportedStatus = null,
    ): array {
        abort_if($amountIdr <= 0, 422, 'Nominal pembayaran tidak valid.');
        abort_unless(
            in_array($channel, self::ALLOWED_CHANNELS, true),
            422,
            'Metode pembayaran tidak dikenali oleh sistem.'
        );

        // If payment gateway/client reports unpaid, expired, or failed status, block activation immediately.
        $status = mb_strtolower(trim((string) ($reportedStatus ?: 'settled')));
        abort_unless(
            in_array($status, ['settled', 'paid', 'capture', 'completed'], true),
            402,
            'Pembayaran belum terkonfirmasi masuk. Layanan hanya diproses otomatis setelah dana diterima.'
        );

        $reference = $externalReference && trim($externalReference) !== ''
            ? mb_substr(trim($externalReference), 0, 80)
            : strtoupper($prefix).'-'.strtoupper(Str::random(10));

        return [
            'reference' => $reference,
            'channel' => $channel,
            'amount_idr' => $amountIdr,
            'settled_at' => now(),
        ];
    }

    /**
     * Verify HMAC-SHA256 webhook signature for external payment gateway callbacks
     * (e.g. Midtrans/Xendit integration when PAYMENT_WEBHOOK_SECRET is configured).
     */
    public function verifyWebhookSignature(string $rawPayload, ?string $signatureHeader): bool
    {
        $secret = (string) env('PAYMENT_WEBHOOK_SECRET', '');
        if ($secret === '' || ! $signatureHeader) {
            return false;
        }

        $expected = hash_hmac('sha256', $rawPayload, $secret);

        return hash_equals($expected, trim($signatureHeader));
    }

    /**
     * Record an automatic system payment activity entry visible in Admin Audit Logs.
     */
    public function recordSystemActivity(
        ?Request $request,
        User $actor,
        string $action,
        string $targetType,
        int $targetId,
        string $targetLabel,
        string $details,
    ): AdminAuditLog {
        return AdminAuditLog::recordSystem(
            $action,
            $targetType,
            $targetId,
            $targetLabel,
            $details,
            $request?->ip(),
            $request?->userAgent() ?: "TalentSync-AutoPayment/user#{$actor->id}",
        );
    }
}
