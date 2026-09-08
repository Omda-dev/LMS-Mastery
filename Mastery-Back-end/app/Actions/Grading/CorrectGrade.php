<?php

namespace App\Actions\Grading;

use App\Models\AttemptAnswer;
use App\Models\GradeChangeAudit;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class CorrectGrade
{
    public function handle(
        AttemptAnswer $answer,
        float $newScore,
        string $actorId,
        string $reason,
    ): AttemptAnswer {
        if (trim($reason) === '') {
            throw new InvalidArgumentException(
                'A written reason is required.'
            );
        }

        return DB::transaction(
            function () use (
                $answer,
                $newScore,
                $actorId,
                $reason
            ) {
                $oldScore = $answer->marks_awarded;

                $answer->update([
                    'marks_awarded' => $newScore,
                    'grading_status' => $answer->grading_status,
                    'graded_by' => $actorId,
                    'graded_at' => now(),
                ]);

                GradeChangeAudit::query()->create([
                    'attempt_id' => $answer->attempt_id,
                    'attempt_answer_id' => $answer->id,
                    'actor_id' => $actorId,
                    'old_value' => [
                        'marks_awarded' => $oldScore,
                    ],
                    'new_value' => [
                        'marks_awarded' => $newScore,
                    ],
                    'reason' => $reason,
                ]);

                return $answer->refresh();
            }
        );
    }
}
