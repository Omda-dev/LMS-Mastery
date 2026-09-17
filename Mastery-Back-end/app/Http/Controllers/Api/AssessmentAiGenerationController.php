<?php

namespace App\Http\Controllers\Api;

use App\Enums\AssessmentAiGenerationTaskStatus;
use App\Enums\QuestionSource;
use App\Enums\QuestionStatus;
use App\Exceptions\QuestionBankGenerationException;
use App\Http\Controllers\Controller;
use App\Jobs\GenerateAssessmentAiBatchJob;
use App\Models\Assessment;
use App\Models\AssessmentAiGenerationTask;
use App\Models\Question;
use App\Services\AI\AiGenerationQuotaService;
use App\Services\Assessment\AssessmentCoverageService;
use App\Services\Assessment\AssessmentGenerationGap;
use App\Services\Assessment\AssessmentGenerationGapService;
use App\Services\Assessment\BlueprintInspector;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;

/**
 * POST   /api/assessments/{assessment}/ai-generation           start
 * GET    /api/assessments/{assessment}/ai-generation           progress
 * POST   /api/assessments/{assessment}/ai-generation/cancel    cancel
 *
 * Background, click-once batched AI generation for an assessment's SAVED
 * blueprint — the actual generation work happens entirely in
 * GenerateAssessmentAiBatchJob; every endpoint here returns immediately
 * (start dispatches the first batch and returns WITHOUT waiting for it to
 * run — see the audit's §10/§11: the whole point is the user can leave the
 * page right after clicking once).
 */
class AssessmentAiGenerationController extends Controller
{
    public function __construct(
        private readonly AssessmentGenerationGapService $gapService,
        private readonly AssessmentCoverageService $coverageService,
        private readonly BlueprintInspector $inspector,
        private readonly AiGenerationQuotaService $quota,
    ) {
    }

    public function start(Request $request, Assessment $assessment): JsonResponse
    {
        // Same canonical authorization AiQuestionGenerationController::generate()
        // already uses (AssessmentPolicy::update: Academic Administrator
        // always, Instructor only their own assessment) — never trust the
        // frontend's own button-disabled logic alone.
        Gate::authorize('update', $assessment);

        $assessment->loadMissing('blueprint.rows.topic', 'blueprint.typeCounts', 'groups');

        if (! $assessment->isGraded()) {
            $exception = QuestionBankGenerationException::notGraded();

            return $this->error($exception->getMessage(), 422, array_merge(['reason' => $exception->reason], $exception->details));
        }

        $reasons = $this->inspector->reasons($assessment);
        if ($reasons !== []) {
            $exception = QuestionBankGenerationException::incompleteBlueprint($reasons);

            return $this->error($exception->getMessage(), 422, array_merge(['reason' => $exception->reason], $exception->details));
        }

        $userId = (int) $request->user()->id;

        $force = (bool) $request->boolean('force', false);

        // Cache::lock is the primary correctness guard for "double-click
        // never creates two tasks" (the migration's partial unique index is
        // defense-in-depth only — see its own comment) — the read-then-create
        // below must be atomic against a second concurrent start() call.
        return Cache::lock("assessment-ai-generation-start:{$assessment->id}", 10)->block(5, function () use ($assessment, $userId, $force) {
            $existing = AssessmentAiGenerationTask::query()
                ->where('assessment_id', $assessment->id)
                ->active()
                ->latest('created_at')
                ->first();

            if ($existing) {
                return $this->success(
                    ['task' => $this->taskArray($existing, $this->gapService->compute($assessment))],
                    'AI generation is already running for this assessment.',
                    200,
                );
            }

            $coverage = $this->coverageService->compute($assessment);
            if ($coverage['is_covered'] && ! $force) {
                return $this->success(
                    ['task' => null, 'covered' => true],
                    'Every blueprint slot is already covered by approved questions in the Question Bank.',
                    200,
                );
            }

            $hasGaps = ! empty($coverage['gaps']) && is_array($coverage['gaps']);
            $uncoveredMissing = null;

            if ($hasGaps && ! $force) {
                $blueprintTopicIds = $assessment->blueprint?->rows?->pluck('topic_id')->unique()->filter()->values()->all() ?? [];

                $inReviewQuestions = Question::query()
                    ->whereIn('source', [QuestionSource::AI->value, QuestionSource::AI_GENERATED->value])
                    ->where('status', QuestionStatus::IN_REVIEW->value)
                    ->whereIn('topic_id', $blueprintTopicIds)
                    ->get(['id', 'topic_id', 'difficulty', 'type']);

                $inReviewCounts = [];
                foreach ($inReviewQuestions as $q) {
                    $qTopic = (string) $q->topic_id;
                    $qDiff = $q->difficulty instanceof \BackedEnum ? $q->difficulty->value : (string) $q->difficulty;
                    $qType = $q->type instanceof \BackedEnum ? $q->type->value : (string) $q->type;
                    $key = "{$qTopic}|{$qDiff}|{$qType}";
                    $inReviewCounts[$key] = ($inReviewCounts[$key] ?? 0) + 1;
                }

                $totalMissingInGaps = 0;
                $runningUncovered = 0;

                foreach ($coverage['gaps'] as $gapItem) {
                    $missing = (int) ($gapItem['missing'] ?? 0);
                    if ($missing <= 0) {
                        continue;
                    }
                    $totalMissingInGaps += $missing;
                    $gapTopic = (string) $gapItem['topic_id'];
                    $gapDiff = (string) $gapItem['difficulty'];
                    $gapType = (string) $gapItem['question_type'];
                    $key = "{$gapTopic}|{$gapDiff}|{$gapType}";

                    $availableInReview = $inReviewCounts[$key] ?? 0;
                    $coveredByInReview = min($missing, $availableInReview);
                    if ($coveredByInReview > 0) {
                        $inReviewCounts[$key] -= $coveredByInReview;
                    }

                    $runningUncovered += ($missing - $coveredByInReview);
                }

                if ($totalMissingInGaps > 0 && $runningUncovered === 0 && empty($coverage['conflicts'] ?? [])) {
                    return $this->success(
                        [
                            'task' => null,
                            'covered' => false,
                            'awaiting_review' => true,
                        ],
                        'All missing requirements have already been generated and are awaiting review in the Question Review queue.',
                        200,
                    );
                }

                if ($totalMissingInGaps > 0) {
                    $uncoveredMissing = $runningUncovered;
                }
            }

            $gap = $this->gapService->compute($assessment);
            $initialRequired = $uncoveredMissing !== null ? $uncoveredMissing : ($coverage['summary']['total_missing'] ?? 0);
            if ($initialRequired <= 0) {
                $initialRequired = $gap->displayRemaining();
            }
            if ($force && $initialRequired <= 0) {
                $initialRequired = (int) ($assessment->blueprint?->typeCounts?->sum('item_count') ?: 5);
            }

            // Explicit generated_count/consecutive_failures — Eloquent never
            // backfills a DB column default into the in-memory model after
            // create(), so leaving these out would make the JSON response
            // below (built from THIS instance) show null instead of 0 until
            // the next fetch.
            $task = AssessmentAiGenerationTask::query()->create([
                'assessment_id' => $assessment->id,
                'user_id' => $userId,
                'status' => AssessmentAiGenerationTaskStatus::QUEUED,
                'initial_required' => $initialRequired,
                'generated_count' => 0,
                'consecutive_failures' => 0,
            ]);

            // Dispatched, NOT awaited — the HTTP response below returns
            // immediately; the first batch runs whenever the queue worker
            // next picks it up (see the final report's operational note on
            // QUEUE_CONNECTION).
            GenerateAssessmentAiBatchJob::dispatch($task->id);

            return $this->success(
                ['task' => $this->taskArray($task, $gap)],
                'AI generation started — this will continue in the background. You can leave this page.',
                202,
            );
        });
    }

    public function show(Request $request, Assessment $assessment): JsonResponse
    {
        Gate::authorize('update', $assessment);
        $assessment->loadMissing('blueprint.rows.topic', 'blueprint.typeCounts');

        $task = AssessmentAiGenerationTask::query()
            ->where('assessment_id', $assessment->id)
            ->latest('created_at')
            ->first();

        // `remaining` is always the LIVE recompute, never
        // initial_required - generated_count (see taskArray()) — the shared
        // bank can be filled or drained by any source between polls.
        $gap = $this->gapService->compute($assessment);
        $quotaUserId = $task ? (int) $task->user_id : (int) $request->user()->id;

        return $this->success([
            'task' => $this->taskArray($task, $gap),
            'quota' => $this->quota->status($quotaUserId),
        ], 'AI generation status retrieved successfully');
    }

    public function cancel(Request $request, Assessment $assessment): JsonResponse
    {
        Gate::authorize('update', $assessment);

        $task = AssessmentAiGenerationTask::query()
            ->where('assessment_id', $assessment->id)
            ->active()
            ->latest('created_at')
            ->first();

        if (! $task) {
            return $this->error('There is no active AI generation task for this assessment.', 404, ['reason' => 'no_active_task']);
        }

        // The next delayed GenerateAssessmentAiBatchJob invocation (already
        // sitting in the `jobs` table) safely no-ops on its own the moment
        // it reloads this task and sees it is no longer active — nothing to
        // remove from the queue here. Already-generated questions are never
        // touched; only FUTURE batches stop.
        $task->update([
            'status' => AssessmentAiGenerationTaskStatus::CANCELLED,
            'cancelled_at' => now(),
            'next_batch_at' => null,
        ]);

        return $this->success(
            ['task' => $this->taskArray($task, $this->gapService->compute($assessment))],
            'AI generation cancelled. Already-generated questions remain in Question Review.',
        );
    }

    /** @return array<string, mixed>|null */
    private function taskArray(?AssessmentAiGenerationTask $task, AssessmentGenerationGap $gap): ?array
    {
        if (! $task) {
            return null;
        }

        $nextBatchInSeconds = $task->next_batch_at
            ? max(0, $task->next_batch_at->getTimestamp() - now()->getTimestamp())
            : null;

        return [
            'id' => $task->id,
            'status' => $task->status->value,
            'initial_required' => $task->initial_required,
            'generated' => $task->generated_count,
            // Live gap recompute — see this method's own caller comments.
            'remaining' => $gap->displayRemaining(),
            'next_batch_in_seconds' => $nextBatchInSeconds,
            'last_error' => $task->last_error,
            'started_at' => $task->started_at?->toISOString(),
            'completed_at' => $task->completed_at?->toISOString(),
            'cancelled_at' => $task->cancelled_at?->toISOString(),
        ];
    }
}
