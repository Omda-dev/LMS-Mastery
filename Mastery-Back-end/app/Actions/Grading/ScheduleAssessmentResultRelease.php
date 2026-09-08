<?php

namespace App\Actions\Grading;

use App\Enums\ResultReleaseModeEnum;
use App\Enums\ResultReleaseStatusEnum;
use App\Models\Assessment;
use App\Models\AssessmentResultRelease;

class ScheduleAssessmentResultRelease
{
    public function handle(
        Assessment $assessment,
        string $scheduledAt,
    ): AssessmentResultRelease {
        return AssessmentResultRelease::query()->updateOrCreate(
            [
                'assessment_id' => $assessment->id,
                'attempt_id' => $assessment->attempts()->latest('submitted_at')->value('id'),
            ],
            [
                'release_mode' => ResultReleaseModeEnum::SCHEDULED,
                'status' => ResultReleaseStatusEnum::PENDING,
                'scheduled_at' => $scheduledAt,
            ]
        );
    }
}
