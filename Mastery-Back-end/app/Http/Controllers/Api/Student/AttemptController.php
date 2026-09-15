<?php

namespace App\Http\Controllers\Api\Student;

use App\Actions\Attempt\SaveAttemptAnswer;
use App\Actions\Attempt\StartAttempt;
use App\Actions\Attempt\SubmitAttempt;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Student\StoreAttemptAnswerRequest;
use App\Http\Requests\Api\Student\StoreAttemptViolationRequest;
use App\Http\Resources\AttemptAnswerResource;
use App\Http\Resources\AttemptResource;
use App\Models\Assessment;
use App\Models\Attempt;
use App\Models\AuditEvent;
use App\Services\Assessment\AttemptLifecycleService;
use App\Services\Security\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

class AttemptController extends Controller
{
    // Anti-cheat lock mode V1: fixed threshold, not an assessment/system
    // setting yet (see the completed audit — a new settings surface isn't
    // justified without proven per-assessment demand).
    private const MAX_VIOLATIONS = 3;

    public function index(Request $request, AttemptLifecycleService $lifecycle): JsonResponse
    {
        $student = $request->user()->student()->firstOrFail();

        $attempts = Attempt::query()
            ->where('student_id', $student->id)
            ->with('assessment')
            ->latest('started_at')
            ->paginate(20);

        $attempts->getCollection()->each(
            fn (Attempt $attempt) => $lifecycle->expireIfNeeded($attempt)
        );

        return $this->success([
            'items' => AttemptResource::collection($attempts)->resolve(),
            'meta' => [
                'current_page' => $attempts->currentPage(),
                'last_page' => $attempts->lastPage(),
                'per_page' => $attempts->perPage(),
                'total' => $attempts->total(),
            ],
        ], 'Attempts retrieved successfully');
    }

    public function results(Request $request): JsonResponse
    {
        $student = $request->user()->student()->firstOrFail();
        $results = Attempt::query()
            ->where('student_id', $student->id)
            ->whereNotNull('released_at')
            ->with([
                'assessment.blueprint',
                'answers.masteryEvidences.topic',
                'answers.assessmentFormQuestion.question.topic',
                'answers.questionVersion.question.topic',
            ])
            ->latest('released_at')
            ->get()
            ->groupBy('assessment_id')
            ->map(fn ($attempts) => $attempts->firstWhere('selected_for_result', true) ?? $attempts->first())
            ->values();

        return $this->success(
            ['items' => AttemptResource::collection($results)->resolve()],
            'Released results retrieved successfully'
        );
    }

    public function store(
        Request $request,
        Assessment $assessment,
        StartAttempt $action,
    ): JsonResponse {
        $student = $request->user()->student()->firstOrFail();

        try {
            $attempt = $action->handle($assessment, $student->id);
        } catch (RuntimeException $exception) {
            return $this->domainError($exception);
        }

        $created = $attempt->wasRecentlyCreated;

        return $this->success(
            AttemptResource::make($attempt),
            $created ? 'Attempt started successfully' : 'Attempt resumed successfully',
            $created ? 201 : 200
        );
    }

    public function show(
        Request $request,
        Attempt $attempt,
        AttemptLifecycleService $lifecycle,
    ): JsonResponse {
        $student = $request->user()->student()->firstOrFail();

        abort_unless($attempt->student_id === $student->id, 403);

        $lifecycle->expireIfNeeded($attempt);
        $attempt->refresh();

        $attempt->load([
            'assessment',
            'form.items.questionVersion',
            'form.formQuestions',
            'answers',
        ]);

        return $this->success(
            AttemptResource::make($attempt),
            'Attempt retrieved successfully'
        );
    }

    public function answer(
        StoreAttemptAnswerRequest $request,
        Attempt $attempt,
        SaveAttemptAnswer $action,
        AuditService $audit,
    ): JsonResponse {
        $student = $request->user()->student()->firstOrFail();

        abort_unless($attempt->student_id === $student->id, 403);

        $authoritativeFields = ['expires_at', 'remaining_seconds', 'state', 'score', 'form_id', 'assessment_form_id', 'item_order_snapshot'];
        $ignoredFields = array_values(array_intersect($authoritativeFields, array_keys($request->all())));
        if ($ignoredFields !== []) {
            $audit->record(
                $request,
                'attempt_tampering',
                'attempt.answer.authoritative_fields',
                'ignored',
                $request->user(),
                ['attempt_id' => $attempt->id, 'ignored_fields' => $ignoredFields]
            );
        }

        try {
            $answer = $action->handle(
                $attempt->id,
                $student->id,
                $request->validated('form_item_id') ?? $request->validated('assessment_form_question_id'),
                ['answer' => $request->validated('answer')]
            );
        } catch (RuntimeException $exception) {
            return $this->domainError($exception);
        }

        return $this->success(
            AttemptAnswerResource::make($answer->load('attempt')),
            'Answer saved successfully'
        );
    }

    public function submit(
        Request $request,
        Attempt $attempt,
        SubmitAttempt $action,
    ): JsonResponse {
        $student = $request->user()->student()->firstOrFail();

        abort_unless($attempt->student_id === $student->id, 403);

        try {
            $submitted = $action->handle($attempt, $student->id);
        } catch (RuntimeException $exception) {
            return $this->domainError($exception);
        }

        return $this->success(
            AttemptResource::make($submitted),
            'Attempt submitted successfully'
        );
    }

    public function violations(
        StoreAttemptViolationRequest $request,
        Attempt $attempt,
        AttemptLifecycleService $lifecycle,
        AuditService $audit,
    ): JsonResponse {
        $student = $request->user()->student()->firstOrFail();

        abort_unless($attempt->student_id === $student->id, 403);

        // Same expiry check every other read endpoint already performs
        // (show()) — an attempt whose deadline has already passed is not
        // "in progress" just because no request has flipped its state row
        // yet. This does not mutate anything a violation itself causes; it
        // only applies the lifecycle's own, pre-existing expiry rule.
        $lifecycle->expireIfNeeded($attempt);
        $attempt->refresh();

        if (! $attempt->isInProgress()) {
            return $this->error('This attempt is no longer active.', 422);
        }

        $type = $request->validated('type');

        $audit->record(
            $request,
            'exam_violation',
            "attempt.violation.{$type}",
            'recorded',
            $request->user(),
            ['attempt_id' => $attempt->id, 'type' => $type]
        );

        $violationCount = $this->violationCount($attempt);

        return $this->success([
            'type' => $type,
            'violation_count' => $violationCount,
            'max_violations' => self::MAX_VIOLATIONS,
            'should_auto_submit' => $violationCount >= self::MAX_VIOLATIONS,
        ], 'Violation recorded successfully');
    }

    // The single source of truth for "how many violations has this attempt
    // accrued" — server-derived from audit_events every time, never a
    // client-sent counter and never a separate stored running total, so
    // there is no race between two near-simultaneous violation posts.
    private function violationCount(Attempt $attempt): int
    {
        return AuditEvent::query()
            ->where('event_type', 'exam_violation')
            ->where('metadata->attempt_id', $attempt->id)
            ->count();
    }

    private function domainError(RuntimeException $exception): JsonResponse
    {
        if ($exception instanceof \Illuminate\Database\QueryException) {
            throw $exception;
        }

        return $this->error($exception->getMessage(), 422);
    }
}
