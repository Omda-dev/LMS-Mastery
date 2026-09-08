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

class AdjustGradeProposal
{
    public function handle(
        GradeProposal $proposal,
        float $finalMarks,
        string|int $actorId,
        string $reason,
    ): GradeProposal {
        if (trim($reason) === '') {
            throw new InvalidArgumentException('A reason is required when adjusting a grade proposal.');
        }

        if ($proposal->status !== GradeProposalStatus::PENDING) {
            throw ValidationException::withMessages([
                'status' => ['Only pending grade proposals can be adjusted.'],
            ]);
        }

        return DB::transaction(function () use ($proposal, $finalMarks, $actorId, $reason) {
            $adjustment = round($finalMarks - (float) ($proposal->proposed_marks ?? 0), 2);

            $proposal->update([
                'status' => GradeProposalStatus::ADJUSTED,
            ]);

            GradeProposalDecision::query()->create([
                'proposal_id' => $proposal->id,
                'decision' => GradeProposalDecisionEnum::ADJUSTED,
                'final_marks' => $finalMarks,
                'adjustment' => $adjustment,
                'decided_by' => $actorId,
                'decided_at' => now(),
                'reason' => $reason,
            ]);

            $answer = $proposal->answer;
            if ($answer) {
                $answer->update([
                    'marks_awarded' => $finalMarks,
                    'grading_status' => GradingStatus::MANUALLY_GRADED,
                    'grading_source' => GradingSource::HUMAN_ADJUSTED,
                    'graded_by' => $actorId,
                    'graded_at' => now(),
                    'feedback' => $reason,
                ]);
            }

            return $proposal->refresh();
        });
    }
}
