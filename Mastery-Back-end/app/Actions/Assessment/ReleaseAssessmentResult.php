<?php

namespace App\Actions\Assessment;

use App\Actions\Grading\ReleaseAssessmentResult as ReleaseAssessmentResultAction;
use App\Models\AssessmentResultRelease;

class ReleaseAssessmentResult
{
    public function __construct(
        private readonly ReleaseAssessmentResultAction $releaseAssessmentResult,
    ) {
    }

    public function handle(
        AssessmentResultRelease $release,
        string $actorId
    ): AssessmentResultRelease {
        return $this->releaseAssessmentResult->handle(
            $release,
            $actorId
        );
    }
}
