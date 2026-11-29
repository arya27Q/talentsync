<?php

namespace App\Http\Controllers\Api\Shared;

use App\Http\Controllers\Controller;
use App\Models\EscrowDispute;
use App\Models\MentoringEnrollment;
use App\Models\Project;
use App\Services\NotificationDispatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class DisputeController extends Controller
{
    public function __construct(private readonly NotificationDispatcher $notifications)
    {
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'reference_type' => ['required', Rule::in(['project', 'mentoring_enrollment', 'wallet'])],
            'reference_id' => ['required', 'integer', 'min:1'],
            'category' => ['required', 'string', 'max:80'],
            'description' => ['required', 'string', 'min:10', 'max:5000'],
        ]);

        $resolvedClass = match ($data['reference_type']) {
            'project' => Project::class,
            'mentoring_enrollment' => MentoringEnrollment::class,
            'wallet' => $request->user()::class,
        };

        $user = $request->user();
        $resolvedId = match ($data['reference_type']) {
            'project' => (function () use ($user, $data) {
                $project = Project::findOrFail($data['reference_id']);
                $isInvolved = (int) $project->msme_id === (int) $user->id
                    || $project->applications()->where('student_id', $user->id)->exists()
                    || $user->hasRole('admin');
                abort_unless($isInvolved, 403, 'Anda tidak terlibat dalam proyek ini sehingga tidak dapat melaporkannya.');

                return $project->id;
            })(),
            'mentoring_enrollment' => (function () use ($user, $data) {
                $enrollment = MentoringEnrollment::with('mentoringClass')->findOrFail($data['reference_id']);
                $isParticipant = (int) $enrollment->student_id === (int) $user->id
                    || (int) ($enrollment->mentoringClass?->mentor_id ?? 0) === (int) $user->id
                    || $user->hasRole('admin');
                abort_unless($isParticipant, 403, 'Anda tidak terdaftar sebagai peserta maupun mentor pada sesi ini.');

                return $enrollment->id;
            })(),
            'wallet' => $user->id,
        };

        $dispute = EscrowDispute::create([
            'reporter_id' => $request->user()->id,
            'reference_type' => $resolvedClass,
            'reference_id' => $resolvedId,
            'category' => $data['category'],
            'description' => $data['description'],
            'status' => 'open',
        ]);

        $this->notifications->send(
            $request->user(),
            'dispute_created',
            'Laporan Kendala Diterima',
            'Tim resolusi TalentSync akan meninjau laporan Anda dalam 1x24 jam.',
            '/settings/help-support',
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Laporan kendala berhasil dikirim ke tim resolusi TalentSync.',
            'data' => [
                'id' => $dispute->id,
                'status' => $dispute->status,
                'created_at' => $dispute->created_at?->toIso8601String(),
            ],
        ], 201);
    }
}

