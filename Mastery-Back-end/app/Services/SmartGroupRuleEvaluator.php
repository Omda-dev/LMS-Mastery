<?php

namespace App\Services;

use App\Enums\SmartGroupConditionFieldEnum;
use App\Enums\SmartGroupConditionOperatorEnum;
use App\Enums\SmartGroupLogicalOperatorEnum;
use App\Models\MasteryGroup;
use App\Models\Student;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use InvalidArgumentException;

class SmartGroupRuleEvaluator
{
    public function evaluate(
        MasteryGroup $group,
        ?array $scopeStudentIds = null
    ): Collection {
        $rule = $group->smartGroupRules()
            ->where('is_active', true)
            ->latest('version')
            ->firstOrFail();

        return $this->evaluateDefinition($rule->rule_definition, $scopeStudentIds);
    }

    public function evaluateDefinition(
        array $definition,
        ?array $scopeStudentIds = null
    ): Collection {
        $query = Student::query();

        if ($scopeStudentIds !== null) {
            $query->whereIn('students.id', $scopeStudentIds);
        }

        $this->applyDefinition(
            $query,
            $definition
        );

        return $query
            ->select('students.id')
            ->pluck('students.id');
    }

    private function applyDefinition(
        Builder $query,
        array $definition
    ): void {
        $operator = $definition['operator'] ?? null;
        $conditions = $definition['conditions'] ?? [];

        if (! in_array(
            $operator,
            SmartGroupLogicalOperatorEnum::values(),
            true
        )) {
            throw new InvalidArgumentException(
                "Unsupported smart group logical operator: {$operator}"
            );
        }

        if (
            $operator ===
            SmartGroupLogicalOperatorEnum::AND->value
        ) {
            foreach ($conditions as $condition) {
                $this->applyCondition(
                    $query,
                    $condition
                );
            }

            return;
        }

        $query->where(function (
            Builder $nested
        ) use ($conditions) {
            foreach (
                $conditions as $index => $condition
            ) {
                $boolean = $index === 0
                    ? 'where'
                    : 'orWhere';

                $this->applyCondition(
                    $nested,
                    $condition,
                    $boolean
                );
            }
        });
    }

    private function applyCondition(
        Builder $query,
        array $condition,
        string $boolean = 'where'
    ): void {
        $field = $condition['field'] ?? null;
        $operator = $condition['operator'] ?? null;
        $value = $condition['value'] ?? null;

        if (
            $field ===
            SmartGroupConditionFieldEnum::ATTEMPT_COUNT->value
        ) {
            $this->applyAttemptCountCondition(
                $query,
                $condition,
                $boolean
            );

            return;
        }

        if (
            $field ===
            SmartGroupConditionFieldEnum::TOPIC_MASTERY->value
            || $field ===
            SmartGroupConditionFieldEnum::MASTERY->value
        ) {
            $this->applyTopicMasteryCondition(
                $query,
                $condition,
                $boolean
            );

            return;
        }

        if (
            $field ===
            SmartGroupConditionFieldEnum::MASTERY_BAND->value
        ) {
            $this->applyMasteryBandCondition(
                $query,
                $condition,
                $boolean
            );

            return;
        }

        if (
            $field ===
            SmartGroupConditionFieldEnum::LAST_ACTIVITY_AT->value
        ) {
            $this->applyLastActivityCondition(
                $query,
                $condition,
                $boolean
            );

            return;
        }

        if (
            $field ===
            SmartGroupConditionFieldEnum::LAST_SCORE->value
        ) {
            $this->applyLastScoreCondition(
                $query,
                $condition,
                $boolean
            );

            return;
        }

        throw new InvalidArgumentException(
            "Unsupported smart group field: {$field}"
        );
    }

    private function applyAttemptCountCondition(
        Builder $query,
        array $condition,
        string $boolean
    ): void {
        $method = $boolean === 'orWhere' ? 'orWhereHas' : 'whereHas';

        $query->{$method}(
            'attempts',
            fn (Builder $attempts) => $attempts->whereNotNull('submitted_at'),
            $this->safeOperator($condition['operator'] ?? SmartGroupConditionOperatorEnum::GREATER_THAN_OR_EQUAL->value),
            (int) ($condition['value'] ?? 0),
        );
    }

    private function applyTopicMasteryCondition(
        Builder $query,
        array $condition,
        string $boolean
    ): void {
        $method = $boolean === 'orWhere'
            ? 'orWhereHas'
            : 'whereHas';

        $query->{$method}(
            'masteryScores',
            function (Builder $mastery) use ($condition) {
                $mastery
                    ->where(
                        'topic_id',
                        $condition['topic_id']
                    )
                    ->where(
                        'score',
                        $condition['operator'],
                        $condition['value']
                    );
                }
            );
    }

    private function applyLastActivityCondition(
        Builder $query,
        array $condition,
        string $boolean
    ): void {
        $this->applyAttemptAggregateCondition(
            $query,
            'submitted_at',
            $condition,
            $boolean
        );
    }

    private function applyLastScoreCondition(
        Builder $query,
        array $condition,
        string $boolean
    ): void {
        $this->applyAttemptAggregateCondition(
            $query,
            'score',
            $condition,
            $boolean
        );
    }

    /**
     * Compare MAX(<column>) over a student's submitted attempts against a value,
     * using a correlated subquery so it works without GROUP BY on PostgreSQL.
     */
    private function applyAttemptAggregateCondition(
        Builder $query,
        string $column,
        array $condition,
        string $boolean
    ): void {
        $operator = $this->safeOperator($condition['operator']);
        $method = $boolean === 'orWhere' ? 'orWhereRaw' : 'whereRaw';

        $subquery = sprintf(
            '(select max("%s") from "attempts" where "attempts"."student_id" = "students"."id" and "attempts"."submitted_at" is not null)',
            $column
        );

        $query->{$method}("{$subquery} {$operator} ?", [$condition['value']]);
    }

    private function applyMasteryBandCondition(
        Builder $query,
        array $condition,
        string $boolean
    ): void {
        $method = $boolean === 'orWhere'
            ? 'orWhereHas'
            : 'whereHas';

        $query->{$method}(
            'masteryScores',
            function (Builder $mastery) use ($condition) {
                $mastery
                    ->where(
                        'topic_id',
                        $condition['topic_id']
                    )
                    ->where(
                        'band',
                        $condition['operator'],
                        $condition['value']
                    );
            }
        );
    }

    private function safeOperator(?string $operator): string
    {
        if (! in_array($operator, SmartGroupConditionOperatorEnum::values(), true)) {
            throw new InvalidArgumentException(
                "Unsupported smart group condition operator: {$operator}"
            );
        }

        return $operator;
    }
}
