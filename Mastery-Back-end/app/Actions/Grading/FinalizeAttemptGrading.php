<?php

namespace App\Actions\Grading;

use App\Actions\Mastery\ProcessGradedAttempt;
use App\Enums\GradingStatus;
use App\Enums\ResultReleaseModeEnum;
use App\Enums\ResultReleaseStatusEnum;
use App\Events\AttemptFullyGraded;
use App\Models\AssessmentResultRelease;
use App\Models\Attempt;
use App\Models\AttemptAnswer;
use App\Services\Assessment\AttemptLifecycleService;
use Illuminate\Support\Facades\DB;

/**
 * AI-assisted grading integration audit finding (Step 15): total-score
 * calculation, graded_at/result_status, result-release, and the downstream
 * AttemptFullyGraded/mastery pipeline used to live ONLY inside
 * GradeAttempt::handle() — reached only from the initial submit-time
 * grading pass. Manual grading (GradingController::grade) and Grade
 * Proposal Accept/Adjust/Reject never re-ran any of it, so an attempt whose
 * LAST outstanding REVIEW_REQUIRED answer was resolved through one of those
 * paths could stay with score=null/graded_at=null forever even though every
 * answer was actually resolved.
 *
 * This is now the single reusable reconciliation point for "a question-level
 * grading decision may have just completed this attempt's grading" — called
 * from GradeAttempt (after the deterministic pass) AND from every place a
 * single answer's grading_status can transition into AUTO_GRADED/
 * MANUALLY_GRADED after that (manual grade, proposal accept/adjust/reject).
 * It never re-grades an answer itself (see GradingService::grade()'s own
 * docblock on why that would corrupt a human decision) — it only ever sums
 * already-awarded marks and decides whether the attempt as a whole is done.
 *
 * Idempotent by construction: once attempts.graded_at is set, every later
 * call is a no-op (the row-locked check below), so the event/mastery
 * pipeline fires exactly once per attempt no matter how many grading
 * decisions call this afterward.
 */
class FinalizeAttemptGrading
{
    public function __construct(
        private readonly AttemptLifecycleService $lifecycle,
    ) {
    }

    public function handle(Attempt $attempt): Attempt
    {
        $justFinalized = false;

        $result = DB::transaction(function () use ($attempt, &$justFinalized) {
            $locked = Attempt::query()->lockForUpdate()->findOrFail($attempt->id);
            $locked->load([
                'answers.questionVersion.question',
                'answers.assessmentFormQuestion.question',
                'assessment',
            ]);

            if ($locked->graded_at !== null) {
                return $locked;
            }

            $allGraded = $locked->answers->every(
                fn (AttemptAnswer $answer): bool => in_array($answer->grading_status, [
                    GradingStatus::AUTO_GRADED,
                    GradingStatus::MANUALLY_GRADED,
                ], true)
            );

            if (! $allGraded) {
                return $locked;
            }

            $locked->update([
                'score' => $locked->answers->sum(fn (AttemptAnswer $answer) => (float) ($answer->marks_awarded ?? 0)),
                'result_status' => 'graded',
                'graded_at' => now(),
            ]);

            $this->lifecycle->applyResultSelection($locked->assessment, $locked->student_id);
            $locked->refresh();

            $this->processRelease($locked);

            $justFinalized = true;

            return $locked->refresh();
        });

        if ($justFinalized) {
            AttemptFullyGraded::dispatch($result);
            app(ProcessGradedAttempt::class)->handle($result);
        }

        return $result;
    }

    /** Exactly the release logic GradeAttempt::handle() used to run inline — unchanged behavior, just centralized. */
    private function processRelease(Attempt $attempt): void
    {
        if (! $attempt->graded_at) {
            return;
        }

        if ($attempt->assessment->result_release_mode === ResultReleaseModeEnum::IMMEDIATE->value) {
            AssessmentResultRelease::query()->updateOrCreate(
                ['assessment_id' => $attempt->assessment_id, 'attempt_id' => $attempt->id],
                [
                    'release_mode' => ResultReleaseModeEnum::IMMEDIATE,
                    'status' => ResultReleaseStatusEnum::RELEASED,
                    'released_at' => now(),
                    'released_by' => null,
                ]
            );
            $attempt->update(['released_at' => now()]);
        }

        if ($attempt->assessment->result_release_mode === ResultReleaseModeEnum::SCHEDULED->value
            && $attempt->assessment->scheduled_release_at) {
            AssessmentResultRelease::query()->updateOrCreate(
                ['assessment_id' => $attempt->assessment_id, 'attempt_id' => $attempt->id],
                [
                    'release_mode' => ResultReleaseModeEnum::SCHEDULED,
                    'status' => ResultReleaseStatusEnum::PENDING,
                    'scheduled_at' => $attempt->assessment->scheduled_release_at,
                ]
            );
        }
    }
}
