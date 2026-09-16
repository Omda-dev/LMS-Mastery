<?php

namespace App\Actions\Grading;

use App\Enums\GradingStatus;
use App\Enums\QuestionType;
use App\Jobs\RequestAiGradeProposal;
use App\Models\Attempt;
use App\Services\Grading\GradingService;
use Illuminate\Support\Facades\DB;

class GradeAttempt
{
    /** Question types the AI grading integration is scoped to for this initial version — see RequestAiGradeProposal/CreateGradeProposal. */
    private const AI_ELIGIBLE_TYPES = [QuestionType::SHORT_ANSWER, QuestionType::OPEN_RESPONSE];

    public function __construct(
        private readonly GradingService $gradingService,
        private readonly FinalizeAttemptGrading $finalizer,
    ) {
    }

    public function handle(Attempt $attempt): Attempt
    {
        DB::transaction(function () use ($attempt) {
            $attempt->load([
                'answers.questionVersion.question',
                'answers.assessmentFormQuestion.question',
            ]);

            // Deterministic grading runs first, exactly as today — this
            // pass no longer finalizes the attempt itself (see
            // GradingService::grade()'s own docblock); FinalizeAttemptGrading
            // below is the single place that now happens.
            $this->gradingService->grade($attempt);
        });

        $graded = $this->finalizer->handle($attempt);

        $this->dispatchAiGradingJobs($graded);

        return $graded;
    }

    /**
     * AI-assisted grading integration: queue a background proposal request
     * for every answer the deterministic pass just left REVIEW_REQUIRED
     * whose delivered question type is AI-eligible (short_answer,
     * open_response only — never single/multiple_response, true_false,
     * numeric, or code, which already have working deterministic graders —
     * see the approved integration contract). Dispatched AFTER both the
     * grading transaction and finalization commit, so a slow/unavailable AI
     * service can never block or delay the student's submit response.
     */
    private function dispatchAiGradingJobs(Attempt $attempt): void
    {
        $attempt->loadMissing([
            'answers.questionVersion.question',
            'answers.assessmentFormQuestion.question',
        ]);

        foreach ($attempt->answers as $answer) {
            if ($answer->grading_status === GradingStatus::REVIEW_REQUIRED
                && in_array($answer->deliveredQuestionType(), self::AI_ELIGIBLE_TYPES, true)) {
                RequestAiGradeProposal::dispatch($answer->id);
            }
        }
    }
}
