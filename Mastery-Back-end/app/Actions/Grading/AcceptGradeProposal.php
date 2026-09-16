<?php

namespace App\Actions\Grading;

use App\Enums\GradeProposalDecision as GradeProposalDecisionEnum;
use App\Enums\GradeProposalStatus;
use App\Enums\GradingSource;
use App\Enums\GradingStatus;
use App\Models\Attempt;
use App\Models\GradeProposal;
use App\Models\GradeProposalDecision;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AcceptGradeProposal
{
    public function __construct(
        private readonly FinalizeAttemptGrading $finalizer,
    ) {
    }

    public function handle(
        GradeProposal $proposal,
        string|int $actorId,
        ?string $reason = null,
    ): GradeProposal {
        $this->assertPending($proposal);

        $attempt = null;

        $updated = DB::transaction(function () use ($proposal, $actorId, $reason, &$attempt) {
            $proposal->update([
                'status' => GradeProposalStatus::ACCEPTED,
            ]);

            GradeProposalDecision::query()->create([
                'proposal_id' => $proposal->id,
                'decision' => GradeProposalDecisionEnum::ACCEPTED,
                'final_marks' => $proposal->proposed_marks,
                'adjustment' => 0.00,
                'decided_by' => $actorId,
                'decided_at' => now(),
                'reason' => $reason,
            ]);

            $answer = $proposal->answer;
            if ($answer) {
                $answer->update([
                    'marks_awarded' => $proposal->proposed_marks,
                    'grading_status' => GradingStatus::MANUALLY_GRADED,
                    'grading_source' => GradingSource::AI_PROPOSED_HUMAN_ACCEPTED,
                    'graded_by' => $actorId,
                    'graded_at' => now(),
                ]);
                $attempt = $answer->attempt;
            }

            return $proposal->refresh();
        });

        // AI-assisted grading integration (audit Step 15): this decision may
        // have just resolved the LAST outstanding answer on its attempt —
        // reconcile outside the transaction above, same as every other
        // grading-decision call site.
        if ($attempt instanceof Attempt) {
            $this->finalizer->handle($attempt);
        }

        return $updated;
    }

    private function assertPending(GradeProposal $proposal): void
    {
        if ($proposal->status !== GradeProposalStatus::PENDING) {
            throw ValidationException::withMessages([
                'status' => ['Only pending grade proposals can be accepted.'],
            ]);
        }
    }
}
