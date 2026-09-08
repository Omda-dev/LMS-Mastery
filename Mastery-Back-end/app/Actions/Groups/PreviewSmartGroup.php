<?php

namespace App\Actions\Groups;

use App\Models\MasteryGroup;
use App\Services\SmartGroupRuleEvaluator;

class PreviewSmartGroup
{
    public function __construct(
        private readonly SmartGroupRuleEvaluator $evaluator,
    ) {
    }

    public function handle(
        MasteryGroup|array $groupOrDefinition,
    ): array {
        $studentIds = $groupOrDefinition instanceof MasteryGroup
            ? $this->evaluator->evaluate($groupOrDefinition)
            : $this->evaluator->evaluateDefinition($groupOrDefinition);

        return [
            'count' => $studentIds->count(),
            'student_ids' => $studentIds->values()->all(),
        ];
    }
}