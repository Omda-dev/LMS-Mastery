<?php

namespace App\Console\Commands;

use App\Enums\AttemptState;
use App\Models\Attempt;
use App\Services\Assessment\AttemptLifecycleService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Phase T-1: finalizes an IN_PROGRESS assessment attempt whose expires_at has
 * already passed, even when the student never sends another request (closed
 * tab, dead browser, etc.). Without this, such an attempt stays IN_PROGRESS
 * indefinitely until any future request happens to touch it.
 *
 * Deliberately reuses the exact canonical finalization path every
 * request-driven expiration already uses —
 * AttemptLifecycleService::expireIfNeeded() — via the new, concurrency-safe
 * expireAttemptIfDue() wrapper. No grading, result-selection, mastery, or
 * result-release logic is duplicated here: state flip + AttemptSubmitted
 * dispatch (inside expireIfNeeded()) is the ONLY thing this command does;
 * the existing GradeSubmittedAttempt listener -> GradeAttempt ->
 * GradingService chain fires exactly as it already does for a manual
 * submit(), completely unmodified.
 *
 * Uses ONLY Attempt.expires_at (server/DB time via now()) to select
 * candidates — never available_from / last_allowed_start / due_at, which
 * govern NEW attempt starts, not an already-started attempt's deadline —
 * and never group membership, which has no bearing on an attempt already
 * in progress (Phase G-1).
 */
#[Signature('assessments:expire-attempts')]
#[Description('Finalize in-progress assessment attempts whose expires_at has passed, even if the student never returns.')]
class ExpireAssessmentAttempts extends Command
{
    public function handle(AttemptLifecycleService $lifecycle): int
    {
        $examined = 0;
        $expired = 0;
        $skipped = 0;
        $failed = 0;

        Attempt::query()
            ->where('state', AttemptState::IN_PROGRESS->value)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->orderBy('id')
            ->chunkById(100, function ($attempts) use ($lifecycle, &$examined, &$expired, &$skipped, &$failed) {
                foreach ($attempts as $attempt) {
                    $examined++;

                    try {
                        if ($lifecycle->expireAttemptIfDue($attempt->id)) {
                            $expired++;
                        } else {
                            // Already finalized by a concurrent request or an
                            // overlapping sweep run between the candidate
                            // query and the row lock landing — not a failure.
                            $skipped++;
                        }
                    } catch (Throwable $exception) {
                        // Per-attempt failure isolation: one bad attempt must
                        // never stop the rest of the sweep. Never log answer
                        // content — only the attempt id and the framework
                        // exception message.
                        $failed++;
                        Log::error('assessments:expire-attempts: failed to finalize one attempt', [
                            'attempt_id' => $attempt->id,
                            'exception' => $exception->getMessage(),
                        ]);
                    }
                }
            });

        $this->info("Examined: {$examined}");
        $this->info("Expired: {$expired}");
        $this->info("Skipped: {$skipped}");
        $this->info("Failed: {$failed}");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
