<?php

namespace App\Services;

use App\Enums\SmartGroupConditionFieldEnum;
use App\Enums\SmartGroupConditionOperatorEnum;
use App\Enums\SmartGroupLogicalOperatorEnum;
use Illuminate\Validation\ValidationException;

class SmartGroupRuleValidator
{
    public function validate(array $definition): void
    {
        if (! isset($definition['operator'])) {
            throw ValidationException::withMessages([
                'rule_definition.operator' => [
                    'Rule logical operator is required.',
                ],
            ]);
        }

        if (! in_array(
            $definition['operator'],
            SmartGroupLogicalOperatorEnum::values(),
            true
        )) {
            throw ValidationException::withMessages([
                'rule_definition.operator' => [
                    'Invalid logical operator.',
                ],
            ]);
        }

        if (
            ! isset($definition['conditions']) ||
            ! is_array($definition['conditions']) ||
            count($definition['conditions']) === 0
        ) {
            throw ValidationException::withMessages([
                'rule_definition.conditions' => [
                    'At least one condition is required.',
                ],
            ]);
        }

        foreach ($definition['conditions'] as $index => $condition) {
            if (! is_array($condition)) {
                throw ValidationException::withMessages([
                    "rule_definition.conditions.$index" => [
                        'Condition must be an object.',
                    ],
                ]);
            }

            $this->validateCondition(
                $condition,
                $index
            );
        }
    }

    private function validateCondition(
        array $condition,
        int $index
    ): void {
        $fieldKey =
            "rule_definition.conditions.$index.field";

        $operatorKey =
            "rule_definition.conditions.$index.operator";

        $valueKey =
            "rule_definition.conditions.$index.value";

        if (! isset($condition['field'])) {
            throw ValidationException::withMessages([
                $fieldKey => [
                    'Condition field is required.',
                ],
            ]);
        }

        if (! in_array(
            $condition['field'],
            SmartGroupConditionFieldEnum::values(),
            true
        )) {
            throw ValidationException::withMessages([
                $fieldKey => [
                    'Unsupported smart group condition field.',
                ],
            ]);
        }

        if (! isset($condition['operator'])) {
            throw ValidationException::withMessages([
                $operatorKey => [
                    'Condition operator is required.',
                ],
            ]);
        }

        if (! in_array(
            $condition['operator'],
            SmartGroupConditionOperatorEnum::values(),
            true
        )) {
            throw ValidationException::withMessages([
                $operatorKey => [
                    'Invalid condition operator.',
                ],
            ]);
        }

        if (! array_key_exists(
            'value',
            $condition
        )) {
            throw ValidationException::withMessages([
                $valueKey => [
                    'Condition value is required.',
                ],
            ]);
        }

        if (
            in_array(
                $condition['field'],
                [
                    SmartGroupConditionFieldEnum::TOPIC_MASTERY->value,
                    SmartGroupConditionFieldEnum::MASTERY->value,
                    SmartGroupConditionFieldEnum::MASTERY_BAND->value,
                    SmartGroupConditionFieldEnum::LAST_ACTIVITY_AT->value,
                    SmartGroupConditionFieldEnum::LAST_SCORE->value,
                ],
                true
            )
            && empty($condition['topic_id'])
        ) {
            throw ValidationException::withMessages([
                "rule_definition.conditions.$index.topic_id" => [
                    'Topic ID is required for this condition.',
                ],
            ]);
        }

        if (
            in_array(
                $condition['field'],
                [
                    SmartGroupConditionFieldEnum::TOPIC_MASTERY->value,
                    SmartGroupConditionFieldEnum::MASTERY->value,
                    SmartGroupConditionFieldEnum::MASTERY_BAND->value,
                    SmartGroupConditionFieldEnum::LAST_ACTIVITY_AT->value,
                    SmartGroupConditionFieldEnum::LAST_SCORE->value,
                ],
                true
            )
            && ! array_key_exists('topic_id', $condition)
        ) {
            throw ValidationException::withMessages([
                "rule_definition.conditions.$index.topic_id" => [
                    'Topic ID is required for this condition.',
                ],
            ]);
        }
    }
}
