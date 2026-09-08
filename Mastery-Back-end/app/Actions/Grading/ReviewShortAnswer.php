<?php

namespace App\Actions\Grading;

use App\Models\AttemptAnswer;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class ReviewShortAnswer
{
    public function handle(
        AttemptAnswer $answer,
        float $score,
        string $reviewerId,
        ?string $comment = null,
    ): AttemptAnswer {
        return DB::transaction(function () use (
            $answer,
            $score,
            $reviewerId,
            $comment
        ) {
            if ($answer->grading_status !== 'manual_review') {
                throw new RuntimeException(
                    'This answer does not require manual review.'
                );
            }

            $answer->update([
                'marks_awarded' => $score,
                'grading_status' => 'graded',
                'grading_source' => 'manual',
                'graded_by' => $reviewerId,
                'feedback' => $comment,
                'graded_at' => now(),
            ]);

            return $answer->refresh();
        });
    }
}
