<?php

namespace App\Jobs;

use App\Actions\Groups\EvaluateSmartGroup;
use App\Enums\GroupType;
use App\Models\MasteryGroup;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class EvaluateSmartGroupsDaily implements ShouldQueue
{
    use Queueable;

    public function handle(
        EvaluateSmartGroup $evaluator,
    ): void {
        MasteryGroup::query()
            ->where(
                'type',
                GroupType::SMART->value
            )
            ->where('status', \App\Enums\GroupStatus::ACTIVE->value)
            ->chunkById(
                100,
                function ($groups) use ($evaluator) {
                    foreach ($groups as $group) {
                        $evaluator->handle(
                            $group,
                            'scheduled'
                        );
                    }
                }
            );
    }
}