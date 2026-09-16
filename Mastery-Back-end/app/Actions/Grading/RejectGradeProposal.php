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

class RejectGradeProposal
{
    public function __construct(
        private readonly FinalizeAttemptGrading $finalizer,
    ) {
    }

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

        if ($manualMarks !== null) {
            if ($manualMarks < 0) {
                throw ValidationException::withMessages([
                    'manual_marks' => ['Manual marks cannot be negative.'],
                ]);
            }

            // Form-specific max-mark enforcement (audit Step 14) — same
            // authoritative source as everywhere else in this integration.
            $maxMark = $proposal->answer?->authoritativeMaxMark();
            if ($maxMark !== null && $manualMarks > $maxMark) {
                throw ValidationException::withMessages([
                    'manual_marks' => ["Manual marks cannot exceed the maximum mark for this question ({$maxMark})."],
                ]);
            }
        }

        $attempt = null;

        $updated = DB::transaction(function () use ($proposal, $actorId, $reason, $manualMarks, &$attempt) {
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
