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
use App\Services\Assessment\AssessmentGenerationBatchPlanner;
use App\Services\Assessment\AssessmentGenerationGapService;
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
        AssessmentGenerationGapService $gapService,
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

        // Always the LATEST saved blueprint, never anything captured at task
        // start (§17) — and always freshly recomputed against the live bank
        // state, which another generation source may have already filled
        // some of since the last batch (§6/§16).
        $gap = $gapService->compute($assessment);
        if ($gap->isCovered() && $task->generated_count >= $task->initial_required) {
            $this->complete($task);

            return;
        }

        $userId = (int) $task->user_id;
        $quotaStatus = $quota->status($userId);
        if ($quotaStatus['remaining'] <= 0) {
            $this->waitForQuota($task, $quotaStatus['reset_in_seconds']);

            return;
        }

        $remainingNeeded = max(0, $task->initial_required - $task->generated_count);
        $plan = $planner->plan($gap, $quotaStatus['remaining'], 5, $remainingNeeded);
        if ($plan->isEmpty()) {
            // Planner-fix audit note: given !isCovered() (checked above,
            // guarantees max(topicTotal, typeTotal) > 0) and quotaRemaining
            // > 0 (checked above) and maxPerBatch's constant default of 5,
            // AssessmentGenerationBatchPlanner::plan() can no longer return
            // an empty plan from this call site — batchSize is always
            // min(three positive numbers). This branch is kept only as a
            // defensive fallback for a genuinely unresolvable future case
            // (e.g. a caller passing maxPerBatch=0), never expected to fire
            // in normal operation; if it ever does, it is never retried.
            $task->update([
                'status' => AssessmentAiGenerationTaskStatus::FAILED,
                'last_error' => 'Remaining blueprint coverage could not be resolved by AI generation alone. Add matching questions manually or adjust the blueprint distribution.',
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

        $result = $importer->import($aiResponse, $genPlan, $user, QuestionStatus::APPROVED);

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

        if ($result->isEmpty()) {
            // AI produced content but none of it was importable (unsupported
            // type / mapping failure / etc.) — not fatal on its own (§13),
            // but must not loop unboundedly; reuses the same bounded
            // failure-count mechanism as a transport failure.
            $this->handleTransientFailure($task, 'The AI Question Bank returned content that could not be imported.');

            return;
        }

        $task->update([
            'generated_count' => $task->generated_count + $result->importedCount(),
            'consecutive_failures' => 0,
        ]);

        $nextGap = $gapService->compute($assessment->fresh());
        if ($nextGap->isCovered() && $task->fresh()->generated_count >= $task->initial_required) {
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
