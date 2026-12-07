<?php

namespace App\Http\Controllers\Api\Mentor;

use App\Http\Controllers\Controller;
use App\Models\MentoringAssignment;
use App\Models\MentoringAssignmentSubmission;
use App\Models\MentoringClass;
use App\Models\MentoringEnrollment;
use App\Models\MentoringMessage;
use App\Services\MediaStorageService;
use App\Services\NotificationDispatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\File;
use Illuminate\Validation\ValidationException;

class MentoringAssignmentController extends Controller
{
    public function __construct(
        private readonly NotificationDispatcher $notifications,
        private readonly MediaStorageService $mediaStorage,
    ) {
    }

    public function store(Request $request, MentoringClass $mentoringClass): JsonResponse
    {
        abort_unless($mentoringClass->mentor_id === $request->user()->id, 403);
        abort_unless(
            in_array($mentoringClass->status, ['open', 'booked', 'in_progress'], true),
            409,
            'Tugas hanya dapat dibuat untuk kelas yang masih aktif.',
        );
        $data = $request->validate([
            'title' => ['required', 'string', 'max:200'],
            'description' => ['nullable', 'string', 'max:10000'],
            'due_at' => ['nullable', 'date', 'after:now'],
        ]);

        $assignment = $mentoringClass->assignments()->create([
            ...$data,
            'mentor_id' => $request->user()->id,
        ]);

        // Broadcast new assignment into every active enrollment's chat & notifications
        // so students see it immediately in Chat AND Ruang Belajar -> Tab Tugas.
        $activeEnrollments = MentoringEnrollment::query()
            ->where('class_id', $mentoringClass->id)
            ->whereIn('status', ['pending', 'accepted', 'attended', 'pending_confirmation'])
            ->get();

        $desc = trim((string) ($assignment->description ?? ''));
        $chatBody = "[Tugas Baru] {$assignment->title}"
            .($desc !== '' ? "\n{$desc}" : '')
            ."\nBuka Ruang Belajar -> Tab Tugas untuk mengerjakan & mengumpulkan.";

        foreach ($activeEnrollments as $enrollment) {
            MentoringMessage::create([
                'enrollment_id' => $enrollment->id,
                'sender_id' => $request->user()->id,
                'message' => $chatBody,
            ]);

            $this->notifications->send(
                recipient: $enrollment->student_id,
                type: 'mentoring_assignment',
                title: 'Tugas Baru dari Peer Mentor',
                body: "{$request->user()->name} memberikan tugas: {$assignment->title}. Buka Ruang Belajar -> Tab Tugas.",
                targetRoute: '/mentoring/ruang-belajar',
                targetArgs: [
                    'enrollment_id' => $enrollment->id,
                    'initial_tab' => 1,
                ],
            );
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Tugas berhasil dibuat dan dikirim ke Ruang Belajar serta Chat murid.',
            'data' => $assignment,
        ], 201);
    }

    public function index(Request $request, MentoringEnrollment $enrollment): JsonResponse
    {
        $this->authorizeParticipant($request, $enrollment);
        $studentView = $enrollment->student_id === $request->user()->id;
        $assignments = MentoringAssignment::query()
            ->where('class_id', $enrollment->class_id)
            ->with(['submissions' => fn ($query) => $studentView ? $query->where('student_id', $request->user()->id) : $query->with('student:id,name')])
            ->orderBy('created_at')
            ->get();

        return response()->json(['status' => 'success', 'data' => $assignments->map(fn (MentoringAssignment $assignment) => [
            'id' => $assignment->id,
            'title' => $assignment->title,
            'description' => $assignment->description,
            'due_at' => $assignment->due_at,
            'submissions' => $assignment->submissions->map(fn (MentoringAssignmentSubmission $submission) => [
                'id' => $submission->id,
                'student_id' => $submission->student_id,
                'student_name' => $submission->student?->name,
                'submission_format' => $submission->submission_format ?? ($submission->deliverable_url ? 'link' : 'note'),
                'submission_notes' => $submission->submission_notes,
                'deliverable_url' => $submission->deliverable_url,
                'file_name' => $submission->file_name,
                'score' => $submission->score,
                'feedback' => $submission->feedback,
                'status' => $submission->status,
                'submitted_at' => $submission->updated_at?->toIso8601String(),
            ]),
        ])]);
    }

    public function submit(Request $request, MentoringAssignment $assignment): JsonResponse
    {
        $data = $request->validate([
            'submission_format' => ['sometimes', 'nullable', Rule::in(['link', 'file', 'note'])],
            'submission_notes' => ['nullable', 'string', 'max:5000'],
            'deliverable_url' => ['nullable', 'url', 'max:2048'],
            'deliverable_file' => ['sometimes', 'nullable', File::types(['pdf'])->max(10 * 1024)],
        ], [
            'deliverable_file.mimes' => 'Berkas tugas wajib berformat PDF (.pdf).',
            'deliverable_file.max' => 'Ukuran berkas PDF maksimal 10 MB.',
            'deliverable_url.url' => 'Masukkan tautan URL yang valid (diawali https://).',
        ]);

        $hasFile = $request->hasFile('deliverable_file');
        $url = isset($data['deliverable_url']) ? trim((string) $data['deliverable_url']) : '';
        $notes = isset($data['submission_notes']) ? trim((string) $data['submission_notes']) : '';
        $format = $data['submission_format'] ?? ($hasFile ? 'file' : ($url !== '' ? 'link' : 'note'));

        if ($format === 'file' && ! $hasFile) {
            throw ValidationException::withMessages([
                'deliverable_file' => ['Pilih berkas tugas berformat PDF (.pdf) terlebih dahulu.'],
            ]);
        }
        if ($format === 'link' && $url === '' && ! $hasFile && $notes === '') {
            throw ValidationException::withMessages([
                'deliverable_url' => ['Masukkan tautan hasil tugas (GitHub, Figma, Google Drive, atau portofolio).'],
            ]);
        }
        if ($format === 'note' && $notes === '' && $url === '' && ! $hasFile) {
            throw ValidationException::withMessages([
                'submission_notes' => ['Tuliskan ringkasan atau jawaban tugas Anda terlebih dahulu.'],
            ]);
        }

        $enrollment = MentoringEnrollment::where('class_id', $assignment->class_id)
            ->where('student_id', $request->user()->id)
            ->whereIn('status', ['accepted', 'attended'])
            ->firstOrFail();
        abort_if($assignment->due_at?->isPast(), 409, 'Batas waktu pengumpulan tugas sudah lewat.');

        $storedPath = null;
        $deliverableUrl = $url !== '' ? $url : null;
        $fileName = null;
        if ($hasFile) {
            $file = $request->file('deliverable_file');
            $uploaded = $this->mediaStorage->upload($file, 'mentoring-submissions');
            $storedPath = $uploaded['path'];
            $deliverableUrl = $uploaded['url'];
            $fileName = $file->getClientOriginalName();
        }

        $payload = [
            'submission_format' => $format,
            'submission_notes' => $notes !== '' ? $notes : null,
            'deliverable_url' => $deliverableUrl,
            'file_name' => $fileName,
        ];

        try {
            $submission = DB::transaction(function () use ($assignment, $request, $payload) {
                $existing = MentoringAssignmentSubmission::where('assignment_id', $assignment->id)
                    ->where('student_id', $request->user()->id)
                    ->lockForUpdate()
                    ->first();
                abort_if($existing && $existing->status !== 'revision_requested', 409, 'Tugas ini sudah dikumpulkan dan menunggu penilaian.');

                if ($existing) {
                    $existing->update([...$payload, 'status' => 'submitted', 'score' => null, 'feedback' => null]);

                    return $existing->fresh();
                }

                return MentoringAssignmentSubmission::create([
                    ...$payload,
                    'assignment_id' => $assignment->id,
                    'student_id' => $request->user()->id,
                    'status' => 'submitted',
                ]);
            }, 3);
        } catch (\Throwable $e) {
            $this->mediaStorage->delete($storedPath);
            throw $e;
        }

        $formatLabel = match ($format) {
            'file' => 'Berkas PDF',
            'note' => 'Catatan Teks',
            default => 'Tautan',
        };
        MentoringMessage::create([
            'enrollment_id' => $enrollment->id,
            'sender_id' => $request->user()->id,
            'message' => "[Pengumpulan Tugas] {$request->user()->name} mengumpulkan tugas \"{$assignment->title}\" (Format: {$formatLabel}).",
        ]);

        $this->notifications->send(
            recipient: $assignment->mentor_id,
            type: 'mentoring_submission',
            title: 'Pengumpulan Tugas Murid',
            body: "{$request->user()->name} telah mengumpulkan tugas \"{$assignment->title}\" ({$formatLabel}). Buka Ruang Belajar Murid untuk menilai.",
        );

        return response()->json(['status' => 'success', 'message' => 'Tugas berhasil dikumpulkan.', 'data' => $submission], 201);
    }

    public function review(Request $request, MentoringAssignmentSubmission $submission): JsonResponse
    {
        $data = $request->validate([
            'score' => ['required', 'integer', 'min:0', 'max:100'],
            'feedback' => ['required', 'string', 'min:3', 'max:5000'],
            'decision' => ['required', Rule::in(['reviewed', 'revision_requested'])],
        ]);
        $assignment = $submission->assignment()->firstOrFail();
        abort_unless($assignment->mentor_id === $request->user()->id, 403);
        abort_unless($submission->status === 'submitted', 409, 'Tugas ini tidak sedang menunggu penilaian.');
        $submission->update(['score' => $data['score'], 'feedback' => $data['feedback'], 'status' => $data['decision']]);

        $statusLabel = $data['decision'] === 'reviewed' ? 'Selesai Dinilai' : 'Perlu Revisi';
        $enrollment = MentoringEnrollment::where('class_id', $assignment->class_id)
            ->where('student_id', $submission->student_id)
            ->latest('id')
            ->first();
        if ($enrollment) {
            MentoringMessage::create([
                'enrollment_id' => $enrollment->id,
                'sender_id' => $request->user()->id,
                'message' => "[Penilaian Tugas] {$assignment->title} · Skor {$data['score']}/100 ({$statusLabel}).\nCatatan: {$data['feedback']}",
            ]);
        }

        $this->notifications->send(
            recipient: $submission->student_id,
            type: 'mentoring_review',
            title: "Tugas {$statusLabel} ({$data['score']}/100)",
            body: "Mentor menilai tugas \"{$assignment->title}\": {$data['feedback']}",
            targetRoute: $enrollment ? '/mentoring/ruang-belajar' : null,
            targetArgs: $enrollment ? ['enrollment_id' => $enrollment->id, 'initial_tab' => 1] : null,
        );

        return response()->json(['status' => 'success', 'message' => 'Penilaian tugas berhasil disimpan.', 'data' => $submission->fresh()]);
    }

    private function authorizeParticipant(Request $request, MentoringEnrollment $enrollment): void
    {
        abort_unless(
            $enrollment->student_id === $request->user()->id
                || $enrollment->mentoringClass()->where('mentor_id', $request->user()->id)->exists(),
            403,
        );
    }
}
