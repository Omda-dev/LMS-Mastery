<?php

namespace App\Actions\Grading;

use App\Enums\GradingSource;
use App\Enums\GradingStatus;
use App\Models\AttemptAnswer;

class GradeObjectiveAnswer
{
    public function handle(
        AttemptAnswer $answer,
        bool $isCorrect,
        ?float $marks = null,
    ): AttemptAnswer {
        $questionMark = $answer->questionVersion?->question?->mark ?? 0;

        $answer->update([
            'marks_awarded' => $marks ?? ($isCorrect ? $questionMark : 0),
            'grading_status' => GradingStatus::AUTO_GRADED,
            'grading_source' => GradingSource::AUTOMATIC,
            'graded_at' => now(),
        ]);

        return $answer->refresh();
    }
}
