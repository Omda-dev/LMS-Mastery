<?php

namespace App\Jobs;

use App\Enums\AssessmentAiGenerationTaskStatus;
use App\Enums\QuestionStatus;
use App\Exceptions\AiGenerationQuotaExceededException;
use App\Exceptions\QuestionBankGenerationException;
use App\Exceptions\QuestionBankServiceException;
use App\Exceptions\QuestionBankTargetException;
use App\Models\Assessment;
use App\Models\AssessmentAiGenerationTask;
use App\Models\User;
use App\Services\AI\AiGenerationQuotaService;
use App\Services\AI\QuestionBankClient;
use App\Services\AI\QuestionBankGenerationRequestBuilder;
use App\Services\AI\QuestionBankImporter;
use App\Services\AI\QuestionBankUserSync;
use App\Services\Assessment\AssessmentCoverageService;
use App\Services\Assessment\AssessmentGenerationBatchPlanner;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;

/**
 * Background, click-once, batched AI generation for one Assessment's saved
 * blueprint (started by AssessmentAiGenerationController::start()). ONE
 * self-rescheduling job class, never a job-per-batch hierarchy — every
 * "next batch" is simply this same job re-dispatched (immediately, or
 * delayed until the shared quota resets / a transient failure's backoff
 * elapses). Every AI-facing call still goes through the exact same,
 * unmodified QuestionBankClient / QuestionBankImporter / QuestionBankUserSync
 * AiQuestionGenerationController's synchronous path already uses — the AI
 * service never learns batching, cooldown, or background-task state exist;
 * Laravel alone orchestrates pacing.
 *
 * Serialized by task id only — never the Assessment/User models themselves —
 * because a delayed job can run long after it was queued; every invocation
 * reloads fresh state from the database rather than trusting anything
 * captured at dispatch time (see also §6 of the implementation brief: the
 * shared Question Bank pool can be filled by an entirely different source
 * between batches, so the live gap is always recomputed here too).
 */
class GenerateAssessmentAiBatchJob implements ShouldQueue
{
    use Queueable;

    /** A transient failure (transport, or "nothing usable was imported") gets this many total attempts before the task is marked permanently failed. */
    private const MAX_CONSECUTIVE_FAILURES = 3;

    /** Backoff after a transient failure — independent of the quota window, short enough not to stall a otherwise-healthy task for long. */
    private const FAILURE_RETRY_DELAY_SECONDS = 45;

    // This job never relies on Laravel's own automatic retry to advance
    // state (every "try again" is an explicit, tracked self-redispatch via
    // handleTransientFailure()/the quota-wait branch below) — a few tries
    // here are only a safety net for a released-by-WithoutOverlapping or a
    // worker-crash-mid-job scenario, both safe to simply re-run handle()
    // from scratch since it always reloads fresh state and no-ops for an
    // inactive task.
    public int $tries = 3;

    public int $timeout = 120;

    public function __construct(public readonly string $taskId)
    {
    }

    /** @return array<int, object> */
    public function middleware(): array
    {
        return [new WithoutOverlapping($this->taskId)];
    }

    public function handle(
        AssessmentCoverageService $coverageService,
        AssessmentGenerationBatchPlanner $planner,
        QuestionBankGenerationRequestBuilder $builder,
        QuestionBankUserSync $userSync,
        QuestionBankClient $client,
        QuestionBankImporter $importer,
        AiGenerationQuotaService $quota,
    ): void {
        $task = AssessmentAiGenerationTask::query()->find($this->taskId);
        if (! $task || ! $task->isActive()) {
            return; // missing / cancelled / completed / failed — nothing left to do
        }

        $assessment = Assessment::query()->find($task->assessment_id);
        $user = User::query()->find($task->user_id);
        if (! $assessment || ! $user) {
            $task->update([
                'status' => AssessmentAiGenerationTaskStatus::FAILED,
                'last_error' => 'The assessment or initiating user no longer exists.',
                'next_batch_at' => null,
            ]);

            return;
        }

        if ($task->status === AssessmentAiGenerationTaskStatus::QUEUED) {
            $task->update(['status' => AssessmentAiGenerationTaskStatus::RUNNING, 'started_at' => $task->started_at ?? now()]);
        }

        $remainingNeeded = max(0, (int) $task->initial_required - (int) $task->generated_count);
        if ($remainingNeeded <= 0) {
            $this->complete($task);

            return;
        }

        // Always evaluate live joint coverage using AssessmentCoverageService —
        // freshly recomputed against the live bank state (which manual authoring,
        // another assessment, or an earlier batch may have already filled).
        $coverage = $coverageService->compute($assessment);
        if ($coverage['is_covered']) {
            $this->complete($task);

            return;
        }

        // On the first batch, if blueprint scaling (e.g. form_count or group scope) indicates
        // a higher total requirement than initially recorded, align initial_required.
        if ($task->generated_count === 0 && ! empty($coverage['summary']['total_missing']) && (int) $coverage['summary']['total_missing'] > (int) $task->initial_required) {
            $task->update(['initial_required' => (int) $coverage['summary']['total_missing']]);
            $task->initial_required = (int) $coverage['summary']['total_missing'];
            $remainingNeeded = (int) $coverage['summary']['total_missing'];
        }

        // For multi-batch tasks where earlier batches imported questions as IN_REVIEW,
        // AssessmentCoverageService (which only counts APPROVED questions) will still report
        // those slots as missing. Adjust coverage gaps by offsetting the already-generated count
        // so subsequent batches do not re-generate the same slots.
        //
        // Bug fix (conflict-planning follow-up): this offset used to only ever
        // touch $adjustedCoverage['gaps'], never ['conflicts']. gaps and
        // conflicts are mutually exclusive within one compute() call
        // (AssessmentCoverageService populates exactly one of the two — see
        // its own $isArbitraryPairing branch), so a conflict-only task's
        // second-and-later batch would recompute the SAME original
        // conflict['missing'] count every time — planFromConflicts() would
        // then keep re-requesting the same amount, over-generating past what
        // the task actually still needs, instead of completing once enough
        // had already been generated (exactly the safeguard gaps already
        // had). Both are now offset from the same shared $toSkip budget —
        // harmless even though only one of the two is ever populated at once.
        $adjustedCoverage = $coverage;
        if ($task->generated_count > 0 && (! empty($adjustedCoverage['gaps']) || ! empty($adjustedCoverage['conflicts']))) {
            $toSkip = (int) $task->generated_count;

            if (! empty($adjustedCoverage['gaps'])) {
                $adjustedGaps = [];
                foreach ($adjustedCoverage['gaps'] as $gap) {
                    $gapMissing = (int) ($gap['missing'] ?? 0);
                    if ($toSkip >= $gapMissing) {
                        $toSkip -= $gapMissing;
                        continue;
                    }
                    if ($toSkip > 0) {
                        $gap['missing'] = $gapMissing - $toSkip;
                        $toSkip = 0;
                    }
                    $adjustedGaps[] = $gap;
                }
                $adjustedCoverage['gaps'] = $adjustedGaps;
            }

            if (! empty($adjustedCoverage['conflicts'])) {
                $adjustedConflicts = [];
                foreach ($adjustedCoverage['conflicts'] as $conflict) {
                    $conflictMissing = (int) ($conflict['missing'] ?? 0);
                    if ($toSkip >= $conflictMissing) {
                        $toSkip -= $conflictMissing;
                        continue;
                    }
                    if ($toSkip > 0) {
                        $conflict['missing'] = $conflictMissing - $toSkip;
                        $toSkip = 0;
                    }
                    $adjustedConflicts[] = $conflict;
                }
                $adjustedCoverage['conflicts'] = $adjustedConflicts;
            }

            if (empty($adjustedCoverage['gaps']) && empty($adjustedCoverage['conflicts'])) {
                $this->complete($task);

                return;
            }
        }

        $userId = (int) $task->user_id;
        $quotaStatus = $quota->status($userId);
        if ($quotaStatus['remaining'] <= 0) {
            $this->waitForQuota($task, $quotaStatus['reset_in_seconds']);

            return;
        }

        $plan = $planner->planFromCoverage($adjustedCoverage, min($quotaStatus['remaining'], $remainingNeeded), 5);
        if ($plan->isEmpty()) {
            $hasConflicts = ! empty($coverage['conflicts'] ?? []);
            $errorMessage = $hasConflicts
                ? 'Remaining blueprint coverage has an unresolved combinatorial conflict between question types and difficulty/topic slots that cannot currently be translated into deterministic AI generation requirements. Adjust the blueprint distribution or add matching questions manually.'
                : 'Remaining blueprint coverage could not be resolved by AI generation alone. Add matching questions manually or adjust the blueprint distribution.';

            $task->update([
                'status' => AssessmentAiGenerationTaskStatus::FAILED,
                'last_error' => $errorMessage,
                'next_batch_at' => null,
            ]);

            return;
        }

        try {
            $genPlan = $builder->forAssessmentPartial($assessment, $plan);
        } catch (QuestionBankGenerationException|QuestionBankTargetException $e) {
            // A topic/module resolution problem is a configuration issue,
            // not a transient one — retrying would fail identically.
            $task->update([
                'status' => AssessmentAiGenerationTaskStatus::FAILED,
                'last_error' => $e->getMessage(),
                'next_batch_at' => null,
            ]);

            return;
        }

        try {
            $userSync->prepare($user, $genPlan->diploma);
        } catch (AuthorizationException $e) {
            $task->update([
                'status' => AssessmentAiGenerationTaskStatus::FAILED,
                'last_error' => $e->getMessage(),
                'next_batch_at' => null,
            ]);

            return;
        }

        // Reserve BEFORE the AI call — the exact same reserve-then-commit-
        // or-rollback pattern DirectQuestionGenerationController uses, and
        // the SAME quota bucket (AiGenerationQuotaService is keyed only by
        // user id, never by entry point) — see §10/§11 of the brief.
        try {
            $reservation = $quota->reserve($userId, $plan->batchSize);
        } catch (AiGenerationQuotaExceededException $e) {
            // Race fix: the status() check above and this reserve() call
            // are not atomic together — a concurrent generation for the
            // SAME shared user-id quota bucket (e.g. a Direct Question Bank
            // request, or another assessment's own background task) can
            // consume the remaining quota in between. This is not a task
            // failure — route back into the exact same WAITING_FOR_QUOTA
            // path a same-turn exhaustion already takes, so the task safely
            // auto-resumes once the window resets instead of propagating an
            // uncaught exception (which would otherwise exhaust Laravel's
            // own queue retry budget and leave the task stuck RUNNING with
            // no terminal/waiting status ever set).
            $this->waitForQuota($task, $e->resetInSeconds);

            return;
        }

        try {
            $aiResponse = $client->generate($genPlan->payload, $userId);
        } catch (QuestionBankServiceException $e) {
            $quota->release($userId, $plan->batchSize, $reservation['reset_at']);
            Log::warning('[AssessmentAiGeneration] transient failure calling the AI service', [
                'task_id' => $task->id,
                'reason' => $e->reason,
            ]);
            $this->handleTransientFailure($task, 'Question Bank generation failed.');

            return;
        }

        $result = $importer->import($aiResponse, $genPlan, $user, QuestionStatus::IN_REVIEW);

        // Only what the AI actually generated is ever "spent" — release
        // whatever it fell short of the reservation by (§11/§13). Uses
        // $result->generated (the AI's own returned count), not the
        // imported count, mirroring DirectQuestionGenerationController's
        // identical quota semantics exactly — a mapping/import failure
        // downstream of a real AI generation is still "generated", just not
        // usable; see QuestionBankImportResult.
        $shortfall = $plan->batchSize - $result->generated;
        if ($shortfall > 0) {
            $quota->release($userId, $shortfall, $reservation['reset_at']);
        }

        if ($result->isEmpty() || $result->importedCount() <= 0) {
            // AI produced content but none of it was importable (unsupported
            // type / mapping failure / etc.) — not fatal on its own (§13),
            // but must not loop unboundedly; reuses the same bounded
            // failure-count mechanism as a transport failure.
            $this->handleTransientFailure($task, 'The AI Question Bank returned content that could not be imported.');

            return;
        }

        $newGeneratedCount = (int) $task->generated_count + $result->importedCount();
        $task->update([
            'generated_count' => $newGeneratedCount,
            'consecutive_failures' => 0,
        ]);

        // Generated questions are imported as IN_REVIEW to preserve human review.
        // Once the required number of questions has been generated and imported,
        // the background generation task is complete. It does NOT wait for reviewer approval
        // or for AssessmentCoverageService to report is_covered.
        if ($newGeneratedCount >= (int) $task->initial_required) {
            $this->complete($task);

            return;
        }

        $nextCoverage = $coverageService->compute($assessment->fresh());
        if ($nextCoverage['is_covered']) {
            $this->complete($task);

            return;
        }

        $nextQuotaStatus = $quota->status($userId);
        if ($nextQuotaStatus['remaining'] <= 0) {
            $this->waitForQuota($task, $nextQuotaStatus['reset_in_seconds']);

            return;
        }

        // Quota still has room right now — continue immediately (no
        // sleep()/usleep(), no held-open request; just another queued job).
        $task->update(['status' => AssessmentAiGenerationTaskStatus::RUNNING, 'next_batch_at' => null]);
        self::dispatch($this->taskId);
    }

    private function complete(AssessmentAiGenerationTask $task): void
    {
        $task->update([
            'status' => AssessmentAiGenerationTaskStatus::COMPLETED,
            'completed_at' => now(),
            'next_batch_at' => null,
        ]);
    }

    private function waitForQuota(AssessmentAiGenerationTask $task, int $resetInSeconds): void
    {
        $resetAt = now()->addSeconds(max(1, $resetInSeconds));
        $task->update(['status' => AssessmentAiGenerationTaskStatus::WAITING_FOR_QUOTA, 'next_batch_at' => $resetAt]);
        self::dispatch($this->taskId)->delay($resetAt);
    }

    /**
     * @param  string  $safeMessage  a bare description of what went wrong,
     *   WITHOUT any "will retry" wording — this method appends the correct
     *   suffix for whichever branch actually applies, so a terminal failure
     *   can never claim a retry is still coming (audit-confirmed message bug).
     */
    private function handleTransientFailure(AssessmentAiGenerationTask $task, string $safeMessage): void
    {
        $failures = $task->consecutive_failures + 1;

        if ($failures >= self::MAX_CONSECUTIVE_FAILURES) {
            $task->update([
                'status' => AssessmentAiGenerationTaskStatus::FAILED,
                'consecutive_failures' => $failures,
                'last_error' => $safeMessage.' Generation could not be completed after multiple attempts.',
                'next_batch_at' => null,
            ]);

            return;
        }

        $resetAt = now()->addSeconds(self::FAILURE_RETRY_DELAY_SECONDS);
        $task->update([
            'status' => AssessmentAiGenerationTaskStatus::WAITING_FOR_QUOTA,
            'consecutive_failures' => $failures,
            'last_error' => $safeMessage.' This will be retried automatically.',
            'next_batch_at' => $resetAt,
        ]);
        self::dispatch($this->taskId)->delay($resetAt);
    }
}
