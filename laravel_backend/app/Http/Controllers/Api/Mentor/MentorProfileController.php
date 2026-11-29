<?php

namespace App\Http\Controllers\Api\Mentor;

use App\Http\Controllers\Controller;
use App\Http\Resources\MentoringPresenter;
use App\Models\CashOutRequest;
use App\Models\MentorPremiumSubscription;
use App\Models\MentorProfile;
use App\Models\MentoringClass;
use App\Models\MentoringEnrollment;
use App\Models\MentoringMessage;
use App\Models\Review;
use App\Models\TimeCoinTransaction;
use App\Models\TimeCoinWallet;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rules\File;

class MentorProfileController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        $profile = MentorProfile::firstOrCreate(
            ['user_id' => $user->id],
            ['verification_status' => 'approved'],
        );

        $classes = MentoringClass::query()
            ->where('mentor_id', $user->id)
            ->withCount('enrollments')
            ->latest('id')
            ->get();
        $classIds = $classes->pluck('id');

        $completedEnrollments = $classIds->isEmpty()
            ? collect()
            : MentoringEnrollment::query()
                ->with('mentoringClass:id,duration_minutes')
                ->whereIn('class_id', $classIds)
                ->where('status', 'completed')
                ->get();

        $totalMinutes = $completedEnrollments->sum(
            fn (MentoringEnrollment $e) => (int) ($e->mentoringClass?->duration_minutes ?? 60),
        );
        $teachingHours = $totalMinutes > 0 ? (int) round($totalMinutes / 60) : 0;

        $studentsCount = $classIds->isEmpty()
            ? 0
            : MentoringEnrollment::query()
                ->whereIn('class_id', $classIds)
                ->whereIn('status', ['accepted', 'attended', 'pending_confirmation', 'completed'])
                ->distinct('student_id')
                ->count('student_id');

        $reviews = Review::query()
            ->with('reviewer:id,name')
            ->where('reviewee_id', $user->id)
            ->latest('id')
            ->take(10)
            ->get();

        $avgRating = $reviews->isNotEmpty()
            ? round((float) $reviews->avg('rating'), 1)
            : (float) ($profile->rating_average ?? 0);

        return response()->json([
            'status' => 'success',
            'data' => [
                ...MentoringPresenter::mentorProfile(
                    $profile->loadMissing('user:id,name,email'),
                ),
                'roles' => $user->roles()->pluck('name')->values()->all(),
                'has_student_role' => $user->hasAssignedRole('student'),
                'rating_average' => $avgRating,
                'teaching_hours' => $teachingHours,
                'students_count' => $studentsCount,
                'classes' => $classes->map(fn (MentoringClass $c) => [
                    'id' => $c->id,
                    'topic' => $c->topic,
                    'description' => $c->description,
                    'duration_minutes' => $c->duration_minutes,
                    'duration_days' => $c->duration_days,
                    'duration_label' => $c->effectiveDurationLabel(),
                    'price_tc' => $c->price_tc,
                    'enrolled_count' => (int) ($c->enrollments_count ?? 0),
                    'status' => $c->status,
                ])->values(),
                'reviews' => $reviews->map(fn (Review $r) => [
                    'id' => $r->id,
                    'reviewer_name' => $r->reviewer?->name ?? 'Mahasiswa',
                    'rating' => (int) $r->rating,
                    'review_text' => $r->review_text ?? '',
                    'created_at' => $r->created_at?->translatedFormat('d M Y') ?? '',
                ])->values(),
            ],
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:150'],
            'title_headline' => ['sometimes', 'nullable', 'string', 'max:150'],
            'bio' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'hourly_rate_tc' => ['sometimes', 'integer', 'min:1', 'max:100000'],
            'avatar_file' => ['sometimes', File::types(['jpg', 'jpeg', 'png'])->max(3 * 1024)],
            'avatar_url' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'remove_avatar' => ['sometimes', 'boolean'],
            'cv_file' => ['sometimes', File::types(['pdf'])->max(5 * 1024)],
            'verification_document_url' => ['sometimes', 'url', 'max:2048'],
            'portfolio_url' => ['sometimes', 'url', 'max:2048'],
        ], [
            'name.required' => 'Nama lengkap wajib diisi.',
            'avatar_file.mimes' => 'Format foto profil hanya mendukung PNG atau JPG/JPEG.',
            'avatar_file.max' => 'Ukuran foto profil maksimal 3 MB.',
            'cv_file.mimes' => 'Format CV harus berupa berkas PDF.',
            'cv_file.max' => 'Ukuran berkas CV maksimal 5 MB.',
        ]);

        $user = $request->user();
        $profile = MentorProfile::firstOrCreate(
            ['user_id' => $user->id],
            ['verification_status' => 'approved'],
        );

        $newAvatarPath = null;
        $newCvPath = null;
        $filesToDeleteAfterSave = [];

        if ($request->hasFile('avatar_file')) {
            $newAvatarPath = $request->file('avatar_file')->store('mentor-avatars', 'public');
            $data['avatar_url'] = Storage::disk('public')->url($newAvatarPath);
            if ($oldAvatar = $this->publicDiskPath($profile->avatar_url)) {
                $filesToDeleteAfterSave[] = $oldAvatar;
            }
        } elseif ($request->boolean('remove_avatar')) {
            $data['avatar_url'] = null;
            if ($oldAvatar = $this->publicDiskPath($profile->avatar_url)) {
                $filesToDeleteAfterSave[] = $oldAvatar;
            }
        } elseif (array_key_exists('avatar_url', $data)) {
            if ($data['avatar_url'] !== $profile->avatar_url && ($oldAvatar = $this->publicDiskPath($profile->avatar_url))) {
                $filesToDeleteAfterSave[] = $oldAvatar;
            }
        }

        if ($request->hasFile('cv_file')) {
            $newCvPath = $request->file('cv_file')->store('mentor-cvs', 'public');
            $data['verification_document_url'] = Storage::disk('public')->url($newCvPath);
            if ($oldCv = $this->publicDiskPath($profile->verification_document_url)) {
                $filesToDeleteAfterSave[] = $oldCv;
            }
        }

        $name = $data['name'] ?? null;
        unset($data['name'], $data['avatar_file'], $data['remove_avatar'], $data['cv_file']);

        if ($profile->verification_status !== 'approved') {
            $data['verification_status'] = 'approved';
            $data['verification_rejection_reason'] = null;
            $data['verification_reviewed_at'] = now();
        }

        try {
            DB::transaction(function () use ($user, $profile, $name, $data) {
                if ($name !== null) {
                    $user->update(['name' => $name]);
                }
                if ($data !== []) {
                    $profile->fill($data)->save();
                }
            });
        } catch (\Throwable $exception) {
            if ($newAvatarPath !== null) {
                Storage::disk('public')->delete($newAvatarPath);
            }
            if ($newCvPath !== null) {
                Storage::disk('public')->delete($newCvPath);
            }
            throw $exception;
        }

        foreach ($filesToDeleteAfterSave as $oldPath) {
            Storage::disk('public')->delete($oldPath);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Profil mentor berhasil diperbarui.',
            'data' => MentoringPresenter::mentorProfile(
                $profile->fresh('user:id,name,email'),
            ),
        ]);
    }

    public function destroyAccount(Request $request): JsonResponse
    {
        $user = $request->user();
        $classIds = MentoringClass::query()->where('mentor_id', $user->id)->pluck('id');

        $hasOngoingEnrollments = $classIds->isNotEmpty() && MentoringEnrollment::query()
            ->whereIn('class_id', $classIds)
            ->whereIn('status', ['pending', 'accepted', 'attended', 'pending_confirmation'])
            ->exists();
        abort_if($hasOngoingEnrollments, 409, 'Selesaikan atau batalkan seluruh sesi mentoring aktif terlebih dahulu sebelum menghapus akun.');

        $wallet = TimeCoinWallet::query()->where('user_id', $user->id)->first();
        abort_if(($wallet?->locked_balance ?? 0) > 0, 409, 'Masih terdapat saldo TimeCoin yang tertahan di escrow.');

        $hasPendingCashOut = CashOutRequest::query()
            ->where('user_id', $user->id)
            ->whereIn('status', ['pending', 'pending_transfer'])
            ->exists();
        abort_if($hasPendingCashOut, 409, 'Tunggu proses penarikan TimeCoin selesai sebelum menghapus akun.');

        $profile = MentorProfile::query()->where('user_id', $user->id)->first();
        $filesToDelete = array_values(array_filter([
            $this->publicDiskPath($profile?->avatar_url),
            $this->publicDiskPath($profile?->verification_document_url),
        ]));

        DB::transaction(function () use ($user, $classIds) {
            $enrollmentIds = $classIds->isEmpty()
                ? collect()
                : MentoringEnrollment::query()->whereIn('class_id', $classIds)->pluck('id');

            $assignmentIds = DB::table('mentoring_assignments')
                ->where('mentor_id', $user->id)
                ->when($classIds->isNotEmpty(), fn ($query) => $query->orWhereIn('class_id', $classIds))
                ->pluck('id');

            if ($assignmentIds->isNotEmpty()) {
                DB::table('mentoring_assignment_submissions')
                    ->whereIn('assignment_id', $assignmentIds)
                    ->delete();
                DB::table('mentoring_assignments')
                    ->whereIn('id', $assignmentIds)
                    ->delete();
            }

            MentoringMessage::query()
                ->where('sender_id', $user->id)
                ->when($enrollmentIds->isNotEmpty(), fn ($query) => $query->orWhereIn('enrollment_id', $enrollmentIds))
                ->delete();

            Review::query()
                ->where('reviewer_id', $user->id)
                ->orWhere('reviewee_id', $user->id)
                ->when($classIds->isNotEmpty(), fn ($query) => $query->orWhereIn('mentoring_class_id', $classIds))
                ->delete();

            if ($enrollmentIds->isNotEmpty()) {
                MentoringEnrollment::query()->whereIn('id', $enrollmentIds)->delete();
            }

            if ($classIds->isNotEmpty()) {
                MentoringClass::query()->whereIn('id', $classIds)->delete();
            }

            MentorPremiumSubscription::query()->where('mentor_id', $user->id)->delete();
            CashOutRequest::query()->where('user_id', $user->id)->delete();

            $walletId = TimeCoinWallet::query()->where('user_id', $user->id)->value('id');
            TimeCoinTransaction::query()
                ->where('sender_id', $user->id)
                ->orWhere('recipient_id', $user->id)
                ->when($walletId !== null, fn ($query) => $query->orWhere('wallet_id', $walletId))
                ->delete();

            if ($walletId !== null) {
                TimeCoinWallet::query()->where('id', $walletId)->delete();
            }

            MentorProfile::query()->where('user_id', $user->id)->delete();
            $user->tokens()->delete();
            $user->delete();
        });

        foreach ($filesToDelete as $path) {
            Storage::disk('public')->delete($path);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Akun mentor berhasil dihapus.',
        ]);
    }

    private function publicDiskPath(?string $url): ?string
    {
        if ($url === null || $url === '') {
            return null;
        }
        $prefix = rtrim(Storage::disk('public')->url(''), '/').'/';
        if (str_starts_with($url, $prefix)) {
            return ltrim(substr($url, strlen($prefix)), '/');
        }
        $parsedPath = parse_url($url, PHP_URL_PATH);
        if (is_string($parsedPath) && str_starts_with($parsedPath, '/storage/')) {
            return ltrim(substr($parsedPath, strlen('/storage/')), '/');
        }

        return null;
    }
}
