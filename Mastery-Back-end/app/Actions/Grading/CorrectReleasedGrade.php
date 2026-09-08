<?php

namespace App\Actions\Grading;

use App\Enums\ResultReleaseStatusEnum;
use App\Models\AttemptAnswer;
use RuntimeException;

class CorrectReleasedGrade
{
    public function __construct(
        private readonly CorrectGrade $correctGrade,
    ) {
    }

    public function handle(
        AttemptAnswer $answer,
        float $newScore,
        string $actorId,
        string $reason,
    ): AttemptAnswer {
        $attempt = $answer->attempt()->with('resultRelease')->first();
        $released = $attempt?->released_at !== null
            || $attempt?->resultRelease?->status === ResultReleaseStatusEnum::RELEASED;

        if (! $released) {
            throw new RuntimeException('Released grades can only be corrected after result release.');
        }

        return $this->correctGrade->handle(
            $answer,
            $newScore,
            $actorId,
            $reason
        );
    }
}
