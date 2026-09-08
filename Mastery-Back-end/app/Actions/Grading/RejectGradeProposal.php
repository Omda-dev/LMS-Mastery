<?php

namespace App\Actions\Grading;

use App\Enums\GradeProposalDecision as GradeProposalDecisionEnum;
use App\Enums\GradeProposalStatus;
use App\Enums\GradingSource;
use App\Enums\GradingStatus;
use App\Models\GradeProposal;
use App\Models\GradeProposalDecision;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class RejectGradeProposal
{
    public function handle(
        GradeProposal $proposal,
        string|int $actorId,
        string $reason,
        ?float $manualMarks = null,
    ): GradeProposal {
        if (trim($reason) === '') {
            throw new InvalidArgumentException('A reason is required when rejecting a grade proposal.');
        }

        if ($proposal->status !== GradeProposalStatus::PENDING) {
            throw ValidationException::withMessages([
                'status' => ['Only pending grade proposals can be rejected.'],
            ]);
        }

        return DB::transaction(function () use ($proposal, $actorId, $reason, $manualMarks) {
            $proposal->update([
                'status' => GradeProposalStatus::REJECTED,
            ]);

            GradeProposalDecision::query()->create([
                'proposal_id' => $proposal->id,
                'decision' => GradeProposalDecisionEnum::REJECTED,
                'final_marks' => $manualMarks,
                'adjustment' => null,
                'decided_by' => $actorId,
                'decided_at' => now(),
                'reason' => $reason,
            ]);

            $answer = $proposal->answer;
            if ($answer && $manualMarks !== null) {
                $answer->update([
                    'marks_awarded' => $manualMarks,
                    'grading_status' => GradingStatus::MANUALLY_GRADED,
                    'grading_source' => GradingSource::MANUAL,
                    'graded_by' => $actorId,
                    'graded_at' => now(),
                    'feedback' => $reason,
                ]);
            }

            return $proposal->refresh();
        });
    }
}
