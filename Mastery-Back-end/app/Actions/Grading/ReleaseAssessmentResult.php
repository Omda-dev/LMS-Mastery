<?php

namespace App\Actions\Grading;

use App\Enums\ResultReleaseStatusEnum;
use App\Models\AssessmentResultRelease;
use Illuminate\Support\Facades\DB;

class ReleaseAssessmentResult
{
    public function handle(
        AssessmentResultRelease $release,
        ?string $actorId,
    ): AssessmentResultRelease {
        return DB::transaction(
            function () use (
                $release,
                $actorId
            ) {
                if (
                    $release->status ===
                    ResultReleaseStatusEnum::RELEASED
                ) {
                    return $release;
                }

                $release->update([
                    'status' =>
                        ResultReleaseStatusEnum::RELEASED,

                    'released_at' => now(),

                    'released_by' => $actorId,
                ]);

                $release->attempt?->update([
                    'released_at' => now(),
                ]);

                return $release->refresh();
            }
        );
    }
}
