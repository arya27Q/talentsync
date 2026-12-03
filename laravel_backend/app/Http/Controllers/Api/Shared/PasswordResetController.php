<?php

namespace App\Http\Controllers\Api\Shared;

use App\Http\Controllers\Controller;
use App\Models\AdminAuditLog;
use App\Models\PasswordResetRequest;
use App\Models\User;
use App\Services\NotificationDispatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class PasswordResetController extends Controller
{
    private const MAX_ATTEMPTS = 5;
    private const CODE_TTL_MINUTES = 15;

    public function __construct(private readonly NotificationDispatcher $notifications)
    {
    }

    /**
     * Public endpoint: User (student / msme / mentor) submits a password reset ticket to Admin.
     */
    public function submitRequest(Request $request): JsonResponse
    {
        $data = $request->validate([
            'identifier' => ['required', 'string', 'max:150'],
            'role' => ['required', 'in:student,msme,mentor'],
            'reason' => ['nullable', 'string', 'max:200'],
        ], [
            'identifier.required' => 'Masukkan email atau NIM akun yang terdaftar.',
            'role.in' => 'Peran akun tidak valid.',
        ]);

        $user = $this->resolveUserByIdentifier($data['identifier'], $data['role']);
        if (! $user) {
            throw ValidationException::withMessages([
                'identifier' => [
                    'Akun tidak ditemukan untuk peran '.$this->roleLabel($data['role']).'. Periksa kembali email/NIM Anda.',
                ],
            ]);
        }

        if ($user->isSuspended()) {
            throw ValidationException::withMessages([
                'identifier' => [
                    'Akun Anda sedang dibekukan oleh Admin TalentSync. Silakan hubungi tim bantuan terlebih dahulu.',
                ],
            ]);
        }

        // Expire stale active codes first
        $this->expireStaleCodesForUser($user->id);

        // Reuse existing pending or active ticket to prevent spamming Admin queue
        $existing = PasswordResetRequest::query()
            ->where('user_id', $user->id)
            ->whereIn('status', ['pending', 'code_issued'])
            ->latest('id')
            ->first();

        if ($existing) {
            if (! empty($data['reason']) && $existing->status === 'pending') {
                $existing->update(['reason' => trim($data['reason'])]);
            }

            $alreadyIssued = $existing->isCodeActive();

            return response()->json([
                'status' => 'success',
                'message' => $alreadyIssued
                    ? 'Admin sudah menerbitkan kode reset 6 digit untuk akun Anda. Silakan masukkan kode tersebut pada tab Masukkan Kode.'
                    : 'Permintaan reset sandi Anda sudah tercatat dan sedang menunggu penerbitan kode 6 digit dari Admin TalentSync.',
                'data' => [
                    'request_id' => $existing->id,
                    'status' => $existing->status,
                    'masked_email' => $this->maskEmail($user->email),
                    'code_expires_at' => $alreadyIssued ? $existing->code_expires_at?->toIso8601String() : null,
                ],
            ]);
        }

        $ticket = PasswordResetRequest::create([
            'user_id' => $user->id,
            'role_name' => $data['role'],
            'email' => $user->email,
            'identifier_input' => trim($data['identifier']),
            'reason' => ! empty($data['reason']) ? trim($data['reason']) : null,
            'status' => 'pending',
        ]);

        AdminAuditLog::recordSystem(
            action: 'system_password_reset_requested',
            targetType: 'password_reset_request',
            targetId: $ticket->id,
            targetLabel: "{$user->name} ({$user->email})",
            details: "Permintaan reset kata sandi peran {$data['role']} diajukan dari aplikasi mobile.",
            ipAddress: $request->ip(),
            userAgent: $request->userAgent(),
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Permintaan reset kata sandi berhasil dikirim ke Admin TalentSync. Setelah Admin menerbitkan kode reset 6 digit, masukkan kode tersebut di tab Masukkan Kode.',
            'data' => [
                'request_id' => $ticket->id,
                'status' => $ticket->status,
                'masked_email' => $this->maskEmail($user->email),
            ],
        ], 201);
    }

    /**
     * Public endpoint: User verifies the 6-digit Admin-issued reset code and sets a new password.
     */
    public function confirmReset(Request $request): JsonResponse
    {
        $data = $request->validate([
            'identifier' => ['required', 'string', 'max:150'],
            'role' => ['required', 'in:student,msme,mentor'],
            'code' => ['required', 'digits:6'],
            'password' => ['required', 'string', 'min:8', 'max:100', 'confirmed'],
        ], [
            'identifier.required' => 'Masukkan email atau NIM akun Anda.',
            'code.required' => 'Masukkan kode reset 6 digit dari Admin.',
            'code.digits' => 'Kode reset wajib terdiri dari 6 angka.',
            'password.min' => 'Kata sandi baru minimal 8 karakter.',
            'password.confirmed' => 'Konfirmasi kata sandi baru tidak cocok.',
        ]);

        $user = $this->resolveUserByIdentifier($data['identifier'], $data['role']);
        if (! $user) {
            throw ValidationException::withMessages([
                'identifier' => ['Akun tidak ditemukan untuk peran '.$this->roleLabel($data['role']).'.'],
            ]);
        }

        if ($user->isSuspended()) {
            throw ValidationException::withMessages([
                'identifier' => ['Akun Anda sedang dibekukan oleh Admin TalentSync.'],
            ]);
        }

        $this->expireStaleCodesForUser($user->id);

        $ticket = PasswordResetRequest::query()
            ->where('user_id', $user->id)
            ->where('status', 'code_issued')
            ->latest('id')
            ->first();

        if (! $ticket || ! $ticket->isCodeActive()) {
            throw ValidationException::withMessages([
                'code' => [
                    'Belum ada kode reset aktif untuk akun ini atau kode sudah kedaluwarsa. Ajukan permintaan baru atau minta Admin menerbitkan ulang kode.',
                ],
            ]);
        }

        if (! Hash::check($data['code'], (string) $ticket->code_hash)) {
            $attempts = $ticket->attempts + 1;
            $updates = ['attempts' => $attempts];
            if ($attempts >= self::MAX_ATTEMPTS) {
                $updates['status'] = 'expired';
                $updates['code_hash'] = null;
                $updates['code_encrypted'] = null;
                $updates['admin_notes'] = 'Kode dibatalkan otomatis setelah 5 kali percobaan gagal.';
            }
            $ticket->update($updates);

            $remaining = max(0, self::MAX_ATTEMPTS - $attempts);
            throw ValidationException::withMessages([
                'code' => [
                    $remaining > 0
                        ? "Kode reset tidak cocok. Sisa percobaan: {$remaining} kali."
                        : 'Kode reset dibatalkan karena terlalu banyak percobaan salah. Minta Admin menerbitkan kode baru.',
                ],
            ]);
        }

        DB::transaction(function () use ($user, $ticket, $data, $request) {
            // Lock ticket row to guarantee single-use atomicity
            $locked = PasswordResetRequest::where('id', $ticket->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'code_issued') {
                abort(409, 'Kode reset sudah digunakan.');
            }

            $user->update(['password' => $data['password']]);
            // Revoke all old sessions so compromised sessions cannot stay logged in
            $user->tokens()->delete();

            $locked->update([
                'status' => 'completed',
                'completed_at' => now(),
                'code_hash' => null,
                'code_encrypted' => null,
            ]);

            $this->notifications->send(
                recipient: $user,
                type: 'security',
                title: 'Kata Sandi Berhasil Diperbarui',
                body: 'Kata sandi akun TalentSync Anda telah berhasil direset menggunakan kode verifikasi Admin. Seluruh sesi perangkat lama telah keluar otomatis.',
            );

            AdminAuditLog::recordSystem(
                action: 'system_password_reset_completed',
                targetType: 'password_reset_request',
                targetId: $locked->id,
                targetLabel: "{$user->name} ({$user->email})",
                details: 'Pengguna menyelesaikan reset kata sandi dan seluruh sesi lama dicabut.',
                ipAddress: $request->ip(),
                userAgent: $request->userAgent(),
            );
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Kata sandi berhasil diperbarui! Silakan masuk menggunakan kata sandi baru Anda.',
        ]);
    }

    /**
     * Admin endpoint: List all password reset requests with active codes for Admin Web Portal.
     */
    public function adminIndex(Request $request): JsonResponse
    {
        // Mark any expired code_issued tickets first
        PasswordResetRequest::query()
            ->where('status', 'code_issued')
            ->whereNotNull('code_expires_at')
            ->where('code_expires_at', '<=', now())
            ->update([
                'status' => 'expired',
                'code_hash' => null,
                'code_encrypted' => null,
            ]);

        $status = trim((string) $request->query('status', ''));
        $search = trim((string) $request->query('search', ''));

        $query = PasswordResetRequest::query()
            ->with(['user:id,name,email', 'issuedByAdmin:id,name'])
            ->latest('id');

        if ($status !== '' && $status !== 'all') {
            $query->where('status', $status);
        }

        if ($search !== '') {
            $escaped = addcslashes($search, '%_\\');
            $query->where(function ($q) use ($escaped) {
                $q->where('email', 'like', "%{$escaped}%")
                    ->orWhere('identifier_input', 'like', "%{$escaped}%")
                    ->orWhereHas('user', fn ($u) => $u->where('name', 'like', "%{$escaped}%"));
            });
        }

        $items = $query->limit(100)->get()->map(fn (PasswordResetRequest $item) => $this->presentForAdmin($item));

        $counts = [
            'pending' => PasswordResetRequest::where('status', 'pending')->count(),
            'code_issued' => PasswordResetRequest::where('status', 'code_issued')->count(),
            'completed' => PasswordResetRequest::where('status', 'completed')->count(),
            'rejected' => PasswordResetRequest::where('status', 'rejected')->count(),
            'expired' => PasswordResetRequest::where('status', 'expired')->count(),
        ];

        return response()->json([
            'status' => 'success',
            'data' => [
                'items' => $items,
                'summary' => $counts,
            ],
        ]);
    }

    /**
     * Admin endpoint: Issue (or re-issue) a fresh 6-digit reset code valid for 15 minutes.
     */
    public function adminIssueCode(Request $request, PasswordResetRequest $passwordResetRequest): JsonResponse
    {
        if (in_array($passwordResetRequest->status, ['completed', 'rejected'], true)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Permintaan ini sudah selesai atau ditolak.',
            ], 409);
        }

        $plainCode = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $expiresAt = now()->addMinutes(self::CODE_TTL_MINUTES);

        $passwordResetRequest->update([
            'status' => 'code_issued',
            'code_hash' => Hash::make($plainCode),
            'code_encrypted' => Crypt::encryptString($plainCode),
            'code_expires_at' => $expiresAt,
            'attempts' => 0,
            'issued_by_admin_id' => $request->user()->id,
            'issued_at' => now(),
            'admin_notes' => $request->input('admin_notes') ? trim((string) $request->input('admin_notes')) : null,
        ]);

        $passwordResetRequest->load(['user:id,name,email', 'issuedByAdmin:id,name']);

        AdminAuditLog::record(
            request: $request,
            action: 'admin_password_reset_code_issued',
            targetType: 'password_reset_request',
            targetId: $passwordResetRequest->id,
            targetLabel: "{$passwordResetRequest->user?->name} ({$passwordResetRequest->email})",
            details: 'Admin menerbitkan kode reset kata sandi 6 digit berlaku 15 menit.',
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Kode reset 6 digit berhasil diterbitkan (berlaku 15 menit). Berikan kode ini kepada pengguna terkait.',
            'data' => array_merge($this->presentForAdmin($passwordResetRequest), [
                'code' => $plainCode,
            ]),
        ]);
    }

    /**
     * Admin endpoint: Reject a password reset request.
     */
    public function adminReject(Request $request, PasswordResetRequest $passwordResetRequest): JsonResponse
    {
        if ($passwordResetRequest->status === 'completed') {
            return response()->json([
                'status' => 'error',
                'message' => 'Permintaan yang sudah selesai tidak dapat ditolak.',
            ], 409);
        }

        $data = $request->validate([
            'admin_notes' => ['nullable', 'string', 'max:255'],
        ]);

        $notes = ! empty($data['admin_notes'])
            ? trim($data['admin_notes'])
            : 'Permintaan tidak dapat diverifikasi oleh Admin.';

        $passwordResetRequest->update([
            'status' => 'rejected',
            'rejected_at' => now(),
            'code_hash' => null,
            'code_encrypted' => null,
            'code_expires_at' => null,
            'issued_by_admin_id' => $request->user()->id,
            'admin_notes' => $notes,
        ]);

        $passwordResetRequest->load(['user:id,name,email', 'issuedByAdmin:id,name']);

        AdminAuditLog::record(
            request: $request,
            action: 'admin_password_reset_rejected',
            targetType: 'password_reset_request',
            targetId: $passwordResetRequest->id,
            targetLabel: "{$passwordResetRequest->user?->name} ({$passwordResetRequest->email})",
            details: "Admin menolak permintaan reset sandi. Catatan: {$notes}",
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Permintaan reset kata sandi ditolak.',
            'data' => $this->presentForAdmin($passwordResetRequest),
        ]);
    }

    private function resolveUserByIdentifier(string $rawIdentifier, string $role): ?User
    {
        $identifier = trim($rawIdentifier);
        if ($identifier === '') {
            return null;
        }

        $user = User::query()
            ->with(['roleRecord', 'roles', 'studentProfile'])
            ->where(function ($q) use ($identifier, $role) {
                $q->where('email', $identifier);
                if ($role === 'student') {
                    $q->orWhereHas('studentProfile', fn ($sp) => $sp->where('student_id_number', $identifier));
                }
            })
            ->first();

        if (! $user) {
            return null;
        }

        return $user->hasAssignedRole($role) ? $user : null;
    }

    private function expireStaleCodesForUser(int $userId): void
    {
        PasswordResetRequest::query()
            ->where('user_id', $userId)
            ->where('status', 'code_issued')
            ->whereNotNull('code_expires_at')
            ->where('code_expires_at', '<=', now())
            ->update([
                'status' => 'expired',
                'code_hash' => null,
                'code_encrypted' => null,
            ]);
    }

    private function presentForAdmin(PasswordResetRequest $item): array
    {
        $activeCode = $item->decryptedActiveCode();
        $remainingSeconds = $item->isCodeActive() && $item->code_expires_at
            ? max(0, now()->diffInSeconds($item->code_expires_at, false))
            : 0;

        return [
            'id' => $item->id,
            'user_id' => $item->user_id,
            'user_name' => $item->user?->name ?? 'Pengguna',
            'email' => $item->email,
            'identifier_input' => $item->identifier_input,
            'role_name' => $item->role_name,
            'role_label' => $this->roleLabel($item->role_name),
            'reason' => $item->reason,
            'status' => $item->status,
            'active_code' => $activeCode,
            'code_expires_at' => $item->code_expires_at?->toIso8601String(),
            'remaining_seconds' => $remainingSeconds,
            'attempts' => $item->attempts,
            'issued_by_name' => $item->issuedByAdmin?->name,
            'issued_at' => $item->issued_at?->toIso8601String(),
            'completed_at' => $item->completed_at?->toIso8601String(),
            'rejected_at' => $item->rejected_at?->toIso8601String(),
            'admin_notes' => $item->admin_notes,
            'created_at' => $item->created_at?->toIso8601String(),
        ];
    }

    private function roleLabel(string $role): string
    {
        return match ($role) {
            'student' => 'Mahasiswa',
            'msme' => 'Mitra UMKM',
            'mentor' => 'Peer Mentor',
            default => ucfirst($role),
        };
    }

    private function maskEmail(string $email): string
    {
        $parts = explode('@', $email);
        if (count($parts) !== 2) {
            return $email;
        }
        $local = $parts[0];
        $visible = mb_substr($local, 0, min(2, mb_strlen($local)));

        return $visible.'***@'.$parts[1];
    }
}
