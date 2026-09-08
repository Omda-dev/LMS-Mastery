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

        $submission = Submission::updateOrCreate(
            [
                'assignment_id' => $assignment->id,
                'student_id' => $student->id,
            ],
            [
                'content' => $request->validated('content'),
                'attachment_url' => $request->validated('attachment_url') ?? null,
                'status' => 'submitted',
                'submitted_at' => now(),
            ]
        );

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
