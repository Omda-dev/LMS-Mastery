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

        // Student-assessment UX fix: the generic "attempt limit reached"
        // banner (AttemptLifecycleService::startOrResume(), thrown only when
        // a start is actually attempted) gave the student no way to know
        // this BEFORE clicking Start. `attempts_used` counts every attempt
        // row regardless of state — deliberately the exact same, unfiltered
        // `->where('student_id', ...)->count()` AttemptLifecycleService
        // itself enforces against, so the number shown here can never
        // disagree with what a real start request would actually do.
        $attemptCounts = Attempt::query()
            ->where('student_id', $student->id)
            ->whereIn('assessment_id', $assessments->pluck('id'))
            ->selectRaw('assessment_id, count(*) as aggregate')
            ->groupBy('assessment_id')
            ->pluck('aggregate', 'assessment_id');

        // So a row whose limit is exhausted can still offer "View result"
        // instead of a dead-end "Start exam".
        $releasedAssessmentIds = Attempt::query()
            ->where('student_id', $student->id)
            ->whereIn('assessment_id', $assessments->pluck('id'))
            ->whereNotNull('released_at')
            ->pluck('assessment_id')
            ->unique();

        $assessments->getCollection()->each(function (Assessment $assessment) use ($activeAttemptIds, $attemptCounts, $releasedAssessmentIds) {
            $assessment->setAttribute('active_attempt_id', $activeAttemptIds->get($assessment->id));
            $assessment->setAttribute('attempts_used', (int) ($attemptCounts->get($assessment->id) ?? 0));
            $assessment->setAttribute('has_released_result', $releasedAssessmentIds->contains($assessment->id));
        });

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

        // Same fields, same source, as index() — see its comment for why
        // attempts_used must exactly mirror AttemptLifecycleService's own
        // unfiltered count.
        $assessment->setAttribute('active_attempt_id', $inProgress?->id);
        $assessment->setAttribute(
            'attempts_used',
            (int) $assessment->attempts()->where('student_id', $student->id)->count()
        );
        $assessment->setAttribute(
            'has_released_result',
            $assessment->attempts()->where('student_id', $student->id)->whereNotNull('released_at')->exists()
        );

        return $this->success(
            AssessmentResource::make($assessment)->resolve(),
            'Assessment retrieved successfully'
        );
    }
}
