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
use InvalidArgumentException;

class AdjustGradeProposal
{
    public function __construct(
        private readonly FinalizeAttemptGrading $finalizer,
    ) {
    }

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

        if ($finalMarks < 0) {
            throw ValidationException::withMessages([
                'final_marks' => ['Final marks cannot be negative.'],
            ]);
        }

        // Form-specific max-mark enforcement (audit Step 14): the
        // authoritative maximum is ALWAYS assessment_form_questions.points,
        // never the AI's own (already-discarded-if-mismatched) max_mark.
        $maxMark = $proposal->answer?->authoritativeMaxMark();
        if ($maxMark !== null && $finalMarks > $maxMark) {
            throw ValidationException::withMessages([
                'final_marks' => ["Final marks cannot exceed the maximum mark for this question ({$maxMark})."],
            ]);
        }

        $attempt = null;

        $updated = DB::transaction(function () use ($proposal, $finalMarks, $actorId, $reason, &$attempt) {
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
                $attempt = $answer->attempt;
            }

            return $proposal->refresh();
        });

        if ($attempt instanceof Attempt) {
            $this->finalizer->handle($attempt);
        }

        return $updated;
    }
}
