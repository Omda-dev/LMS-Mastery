<?php

namespace App\Http\Controllers\Api\Student;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Student\StoreSubmissionRequest;
use App\Http\Resources\SubmissionResource;
use App\Models\Assignment;
use App\Models\Submission;
use App\Models\User;
use App\Services\Notifications\InAppNotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class SubmissionController extends Controller
{
    use ResolvesStudentProfile;

    public function store(
        StoreSubmissionRequest $request,
        Assignment $assignment
    ): JsonResponse {
        $student = $this->studentFor($request);

        abort_unless($student->canAccessAssignment($assignment), 403);

        if (
            $assignment->due_at &&
            now()->greaterThan($assignment->due_at)
        ) {
            return $this->error('Assignment deadline has passed.', 422);
        }

        $existing = Submission::query()
            ->where('assignment_id', $assignment->id)
            ->where('student_id', $student->id)
            ->first();

        // Same disk-storage pattern WorkPlacementController::attach() already
        // uses for instructor-uploaded assignment attachments, applied here to
        // the student's own submitted report file.
        $reportFields = [];
        if ($request->hasFile('report')) {
            $file = $request->file('report');
            $extension = $file->getClientOriginalExtension();
            $storedPath = 'submission-attachments/'.Str::uuid()->toString().($extension !== '' ? '.'.$extension : '');
            Storage::disk('local')->put($storedPath, file_get_contents($file->getRealPath()));

            $reportFields = [
                'report_original_name' => $file->getClientOriginalName(),
                'report_disk' => 'local',
                'report_path' => $storedPath,
                'report_mime_type' => $file->getMimeType(),
                'report_size_bytes' => $file->getSize(),
            ];
        }

        $submission = Submission::updateOrCreate(
            [
                'assignment_id' => $assignment->id,
                'student_id' => $student->id,
            ],
            array_merge([
                'content' => $request->validated('content'),
                'attachment_url' => $request->validated('attachment_url') ?? null,
                'sql_content' => $request->validated('sql_content') ?? null,
                'status' => 'submitted',
                'submitted_at' => now(),
            ], $reportFields)
        );

        // A resubmitted report replaces the previous one on disk instead of
        // leaving it orphaned there.
        if ($reportFields && $existing?->report_path && $existing->report_path !== $reportFields['report_path']) {
            Storage::disk($existing->report_disk ?: 'local')->delete($existing->report_path);
        }

        $recipients = User::query()->whereKey($assignment->created_by)->get();
        app(InAppNotificationService::class)->sendToUsers(
            $recipients,
            'approval',
            'Assignment submitted',
            "{$student->full_name} submitted {$assignment->title} for grading.",
            'instructor-grading',
            ['assignmentId' => $assignment->id, 'submissionId' => $submission->id],
        );

        return $this->success(
            SubmissionResource::make($submission),
            'Assignment submitted successfully',
            201
        );
    }

    public function show(
        Request $request,
        Submission $submission
    ): JsonResponse {
        $student = $this->studentFor($request);

        abort_unless(
            $submission->student_id === $student->id,
            403
        );

        return $this->success(
            SubmissionResource::make($submission->load('assignment')),
            'Submission retrieved successfully'
        );
    }
}
