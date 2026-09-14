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
        ?array $scopeStudentIds = null,
    ): array {
        $studentIds = $groupOrDefinition instanceof MasteryGroup
            ? $this->evaluator->evaluate($groupOrDefinition, $scopeStudentIds)
            : $this->evaluator->evaluateDefinition($groupOrDefinition, $scopeStudentIds);

        $matchingStudents = \App\Models\Student::query()
            ->whereIn('id', $studentIds)
            ->get(['id', 'full_name', 'external_id'])
            ->all();

        return [
            'count' => $studentIds->count(),
            'matched_count' => $studentIds->count(),
            'student_ids' => $studentIds->values()->all(),
            'matching_students' => $matchingStudents,
        ];
    }
}