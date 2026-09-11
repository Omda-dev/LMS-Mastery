<?php

namespace App\Http\Controllers\Api\Student;

use App\Enums\AssessmentStatus;
use App\Enums\AttemptState;
use App\Http\Controllers\Controller;
use App\Http\Resources\AssessmentResource;
use App\Models\Assessment;
use App\Models\Attempt;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AssessmentController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $student = $request->user()->student()->firstOrFail();

        $assessments = Assessment::query()
            ->where('status', AssessmentStatus::PUBLISHED->value)
            ->visibleToStudent($student)
            ->latest()
            ->paginate(20);

        // Phase O-1: the frontend must be able to keep "Resume" available for
        // an assessment that is otherwise upcoming/closed, without a second
        // request per row. One grouped query, no N+1.
        $activeAttemptIds = Attempt::query()
            ->where('student_id', $student->id)
            ->where('state', AttemptState::IN_PROGRESS->value)
            ->whereIn('assessment_id', $assessments->pluck('id'))
            ->pluck('id', 'assessment_id');

        $assessments->getCollection()->each(
            fn (Assessment $assessment) => $assessment->setAttribute(
                'active_attempt_id',
                $activeAttemptIds->get($assessment->id)
            )
        );

        return $this->success([
            'items' => AssessmentResource::collection($assessments)->resolve(),
            'meta' => [
                'current_page' => $assessments->currentPage(),
                'last_page' => $assessments->lastPage(),
                'per_page' => $assessments->perPage(),
                'total' => $assessments->total(),
            ],
        ], 'Assessments retrieved successfully');
    }

    public function show(
        Request $request,
        Assessment $assessment
    ): JsonResponse {
        abort_if(
            $assessment->status !== AssessmentStatus::PUBLISHED,
            404
        );

        $student = $request->user()->student()->firstOrFail();

        // Assigned Groups (G-1): a student outside every group assigned to
        // this assessment must not be able to bypass the index by calling
        // show() directly. Same 404 (hide existence) convention already used
        // by Student\GroupController::show() for an out-of-scope resource.
        abort_unless($assessment->isVisibleToStudent($student), 404);

        $inProgress = $assessment->attempts()
            ->where('student_id', $student->id)
            ->where('state', 'in_progress')
            ->latest('started_at')
            ->first();

        return $this->success([
            ...AssessmentResource::make($assessment)->resolve(),
            'active_attempt_id' => $inProgress?->id,
        ], 'Assessment retrieved successfully');
    }
}
