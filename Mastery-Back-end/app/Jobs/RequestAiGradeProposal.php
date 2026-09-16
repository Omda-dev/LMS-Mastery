<?php

namespace App\Jobs;

use App\Actions\Grading\CreateGradeProposal;
use App\Enums\GradingStatus;
use App\Models\AttemptAnswer;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

/**
 * AI-assisted grading integration: the queued job that keeps the external
 * AI call off the student submission path (see GradeAttempt::dispatchAiGradingJobs()).
 * Receives only the stable attempt_answer_id — never a serialized model —
 * and reloads all state fresh from the database on every run, exactly the
 * same "never trust what was captured at dispatch time" convention
 * GenerateAssessmentAiBatchJob already established for this codebase's other
 * AI-adjacent background work.
 *
 * No sleep()/usleep() anywhere in this class or anything it calls.
 *
 * Failure handling: any permanent failure (retries exhausted) is a pure
 * no-op from the grading system's point of view — CreateGradeProposal never
 * writes a partial/corrupt proposal, so a failed job simply leaves the
 * answer exactly as REVIEW_REQUIRED, still visible in the Grading Queue,
 * ready for manual grading. Laravel's own failed_jobs table is the ops-level
 * visibility surface; no separate tracking is added here.
 */
class RequestAiGradeProposal implements ShouldQueue
{
    use Queueable;

    /** A transient HTTP failure gets a few tries; each one is a fresh, idempotent re-run — never a source of duplicate proposals (see CreateGradeProposal's guards). */
    public int $tries = 3;

    /** Backoff between retries, in seconds — short enough not to stall the Grading Queue's freshness for long. */
    public array $backoff = [10, 30, 60];

    /** Bounds a single attempt's external HTTP call; comfortably above ai_grading.timeout's own request timeout. */
    public int $timeout = 30;

    public function __construct(public readonly string $attemptAnswerId)
    {
    }

    /** @return array<int, object> */
    public function middleware(): array
    {
        return [new WithoutOverlapping($this->attemptAnswerId)];
    }

    public function handle(CreateGradeProposal $action): void
    {
        $answer = AttemptAnswer::query()->find($this->attemptAnswerId);

        if (! $answer) {
            return;
        }

        // The instructor may have already graded this answer manually (or a
        // previously-resolved proposal decision already settled it) between
        // dispatch and this run — discard rather than overwrite human work.
        if (! in_array($answer->grading_status, [GradingStatus::PENDING, GradingStatus::REVIEW_REQUIRED], true)) {
            return;
        }

        $action->handle($answer);
    }
}
