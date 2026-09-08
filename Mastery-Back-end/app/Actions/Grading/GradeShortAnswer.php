<?php

namespace App\Actions\Grading;

use App\Enums\GradingSource;
use App\Enums\GradingStatus;
use App\Models\AttemptAnswer;

class GradeShortAnswer
{
    public function handle(
        AttemptAnswer $answer,
        float $similarity,
        float $threshold = 90.0,
    ): AttemptAnswer {
        if ($similarity >= $threshold) {
            $answer->update([
                'marks_awarded' => $answer->questionVersion?->question?->mark ?? 0,
                'grading_status' => GradingStatus::MANUALLY_GRADED,
                'grading_source' => GradingSource::MANUAL,
                'graded_at' => now(),
            ]);

            return $answer->refresh();
        }

        if ($similarity >= max(0, $threshold - 10)) {
            $answer->update([
                'marks_awarded' => null,
                'grading_status' => GradingStatus::REVIEW_REQUIRED,
                'grading_source' => null,
                'graded_at' => null,
            ]);

            return $answer->refresh();
        }

        $answer->update([
            'marks_awarded' => 0,
            'grading_status' => GradingStatus::AUTO_GRADED,
            'grading_source' => GradingSource::AUTOMATIC,
            'graded_at' => now(),
        ]);

        return $answer->refresh();
    }
}
