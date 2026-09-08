<?php

namespace App\Actions\Groups;

use App\Enums\GroupStatus;
use App\Enums\GroupType;
use App\Models\MasteryGroup;

class ReevaluateSmartGroupsForStudent
{
    private readonly EvaluateSmartGroup $evaluator;

    public function __construct(
        ?EvaluateSmartGroup $evaluator = null,
    ) {
        $this->evaluator = $evaluator ?? app(EvaluateSmartGroup::class);
    }

    public function handle(string $studentId): void
    {
        $groups = MasteryGroup::query()
            ->where('type', GroupType::SMART->value)
            ->where('status', GroupStatus::ACTIVE->value)
            ->get();

        foreach ($groups as $group) {
            $this->evaluator->handle($group, 'mastery_changed');
        }
    }
}
