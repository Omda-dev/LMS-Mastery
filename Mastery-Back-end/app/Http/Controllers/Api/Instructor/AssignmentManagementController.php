<?php

namespace App\Http\Controllers\Api\Instructor;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Instructor\GradeSubmissionRequest;
use App\Http\Requests\Api\Instructor\StoreInstructorAssignmentRequest;
use App\Http\Resources\AssignmentResource;
use App\Http\Resources\SubmissionResource;
use App\Models\Assignment;
use App\Models\Submission;
use App\Models\WorkPlacement;
use App\Services\Notifications\InAppNotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class AssignmentManagementController extends Controller
{
    public function store(StoreInstructorAssignmentRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $status = $validated['status'] ?? 'published';

        $assignment = DB::transaction(function () use ($request, $validated, $status) {
            $assignment = Assignment::query()->create([
                'created_by' => $request->user()->id,
                'title' => $validated['title'],
                'description' => $validated['description'] ?? null,
                'due_at' => $validated['due_at'] ?? null,
                'status' => $status,
            ]);

            foreach ($validated['group_ids'] ?? [] as $groupId) {
                $assignment->targets()->create([
                    'target_type' => 'group',
                    'target_id' => $groupId,
                ]);
            }

            foreach ($validated['student_ids'] ?? [] as $studentId) {
                $assignment->targets()->create([
                    'target_type' => 'student',
                    'target_id' => $studentId,
                ]);
            }

            if (! empty($validated['academic_node_id'])) {
                WorkPlacement::query()->create([
                    'academic_node_id' => $validated['academic_node_id'],
                    'work_type' => 'assignment',
                    'assignment_id' => $assignment->id,
                    'created_by' => $request->user()->id,
                    'status' => $status === 'published' ? 'published' : 'draft',
                ]);
            }

            return $assignment->load(['targets', 'placements.academicNode']);
        });

        return $this->success(
            AssignmentResource::make($assignment),
            'Assignment created successfully',
            201
        );
    }

    public function submissions(Assignment $assignment): JsonResponse
    {
        abort_unless(
            (string) $assignment->created_by === (string) request()->user()->id
            || request()->user()->hasAnyRole([
                \App\Enums\RoleEnum::ACADEMIC_ADMINISTRATOR->value,
                \App\Enums\RoleEnum::SYSTEM_ADMINISTRATOR->value,
            ]),
            403
        );

        $submissions = $assignment->submissions()
            ->with(['student.user', 'assignment'])
            ->latest('submitted_at')
            ->get();

        return $this->success(
            SubmissionResource::collection($submissions),
            'Assignment submissions retrieved successfully'
        );
    }

    public function grade(GradeSubmissionRequest $request, Submission $submission): JsonResponse
    {
        $assignment = $submission->assignment;
        abort_unless(
            $assignment
            && (
                (string) $assignment->created_by === (string) $request->user()->id
                || $request->user()->hasAnyRole([
                    \App\Enums\RoleEnum::ACADEMIC_ADMINISTRATOR->value,
                    \App\Enums\RoleEnum::SYSTEM_ADMINISTRATOR->value,
                ])
            ),
            403
        );

        $submission->update([
            'grade' => $request->validated('grade'),
            'feedback' => $request->validated('feedback') ?? $submission->feedback,
            'status' => 'graded',
            'graded_at' => now(),
        ]);

        app(InAppNotificationService::class)->send(
            $submission->student->user,
            'grade',
            'Assignment graded',
            "Your {$assignment->title} submission was graded.",
            'assignments',
            ['assignmentId' => $assignment->id],
        );

        return $this->success(
            SubmissionResource::make($submission->fresh()->load(['student.user', 'assignment'])),
            'Submission graded successfully'
        );
    }
}
