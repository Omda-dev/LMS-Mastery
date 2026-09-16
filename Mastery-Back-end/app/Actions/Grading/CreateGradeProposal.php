<?php

namespace App\Actions\Grading;

use App\Contracts\AI\AiGradingClientInterface;
use App\Contracts\Repositories\GradeProposalRepositoryInterface;
use App\Enums\GradeProposalStatus;
use App\Enums\GradingStatus;
use App\Models\AttemptAnswer;
use App\Models\GradeProposal;
use Illuminate\Support\Facades\DB;

/**
 * AI-assisted grading integration: this action turns a validated AI
 * response into a PENDING GradeProposal — never a direct write to
 * AttemptAnswer.marks_awarded (see AcceptGradeProposal/AdjustGradeProposal/
 * RejectGradeProposal for how a proposal eventually becomes a final mark).
 *
 * `confidence` is no longer required to reach a threshold before a proposal
 * is created: the approved AI contract ({question_id, grade, max_mark, why})
 * has no confidence field at all, and this action must never fabricate one
 * (never 1.0/100%) to force the old placeholder-contract's threshold check
 * to pass. When a client DOES supply a confidence (kept for forward
 * compatibility with any future AI contract that adds one), the existing
 * mastery.ai_grading_confidence_threshold gate still applies; a null
 * confidence simply skips that gate entirely rather than being treated as
 * "below threshold".
 */
class CreateGradeProposal
{
    public function __construct(
        private readonly AiGradingClientInterface $aiClient,
        private readonly GradeProposalRepositoryInterface $repository,
    ) {}

    public function handle(
        AttemptAnswer $answer
    ): ?GradeProposal {
        // Idempotency, phase 1: skip the AI call entirely when a pending
        // proposal already exists for this answer (e.g. a job retry after a
        // transient failure that actually DID persist a proposal before
        // erroring on something downstream).
        if ($this->repository->hasPendingForAnswer($answer->id)) {
            return null;
        }

        $result = $this->aiClient->proposeGrade($answer);

        if ($result === null) {
            return null;
        }

        $confidence = $result['confidence'] !== null ? (float) $result['confidence'] : null;

        $threshold = config(
            'mastery.ai_grading_confidence_threshold',
            0.80
        );

        if ($confidence !== null && $confidence < $threshold) {
            return null;
        }

        return DB::transaction(function () use ($answer, $result, $confidence) {
            // Re-check under a row lock: an instructor may have graded this
            // answer manually, or another request for the same answer may
            // have already completed, while the AI call was in flight.
            // Discarding here — never overwriting a human decision — is the
            // exact behavior required for "instructor grades before AI
            // returns" and "AI response arrives twice".
            $fresh = AttemptAnswer::query()->lockForUpdate()->find($answer->id);

            if (! $fresh || ! in_array($fresh->grading_status, [
                GradingStatus::PENDING,
                GradingStatus::REVIEW_REQUIRED,
            ], true)) {
                return null;
            }

            if ($this->repository->hasPendingForAnswer($fresh->id)) {
                return null;
            }

            return $this->repository->create([
                'attempt_answer_id' => $fresh->id,
                'proposed_marks' => $result['proposed_marks'],
                'confidence' => $confidence,
                'justification' => $result['justification'],
                'model_version' => $result['model_version'],
                'status' => GradeProposalStatus::PENDING,
            ]);
        });
    }
}
