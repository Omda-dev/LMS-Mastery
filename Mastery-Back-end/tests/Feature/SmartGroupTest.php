<?php

namespace Tests\Feature;

use App\Actions\Groups\CreateSmartGroup;
use App\Actions\Groups\EvaluateSmartGroup;
use App\Actions\Groups\PreviewSmartGroup;
use App\Enums\RoleEnum;
use App\Enums\SmartGroupLogicalOperatorEnum;
use App\Models\MasteryScore;
use App\Models\Student;
use App\Models\Topic;
use App\Models\User;
use App\Services\SmartGroupRuleEvaluator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Tests\TestCase;

class SmartGroupTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    public function test_preview_and_evaluation_share_and_or_semantics(): void
    {
        $student = $this->student();
        $topic = Topic::query()->create([
            'crm_external_id' => 'TOP-SMART',
            'name' => 'Smart Topic',
            'is_active' => true,
        ]);
        MasteryScore::query()->create([
            'student_id' => $student->id,
            'topic_id' => $topic->id,
            'score' => 88,
            'band' => 'strong',
            'confidence' => 0.9,
            'evidence_count' => 4,
            'calculated_at' => now(),
        ]);

        $definition = [
            'operator' => SmartGroupLogicalOperatorEnum::AND->value,
            'conditions' => [
                ['field' => 'topic_mastery', 'topic_id' => $topic->id, 'operator' => '>=', 'value' => 80],
                ['field' => 'mastery_band', 'topic_id' => $topic->id, 'operator' => '=', 'value' => 'strong'],
            ],
        ];

        $group = app(CreateSmartGroup::class)->handle(['name' => 'Canonical Smart Group'], $definition);
        app(EvaluateSmartGroup::class)->handle($group);
        $preview = app(PreviewSmartGroup::class)->handle($group);

        $this->assertSame([$student->id], $group->fresh()->smartGroupMemberships()->pluck('student_id')->all());
        $this->assertSame(1, $preview['count']);
        $this->assertSame([$student->id], $preview['student_ids']);
    }

    /**
     * Regression: attempt_count / last_score / last_activity_at built invalid
     * SQL ("having where ...") and threw on PostgreSQL. They must now evaluate
     * under both AND and OR logical operators.
     */
    public function test_attempt_based_conditions_evaluate_without_sql_error(): void
    {
        $evaluator = app(SmartGroupRuleEvaluator::class);

        $conditions = [
            ['field' => 'attempt_count', 'operator' => '>=', 'value' => 3],
            ['field' => 'last_score', 'operator' => '>=', 'value' => 50],
            ['field' => 'last_activity_at', 'operator' => '>=', 'value' => '2020-01-01 00:00:00'],
        ];

        foreach ($conditions as $condition) {
            foreach ([SmartGroupLogicalOperatorEnum::AND->value, SmartGroupLogicalOperatorEnum::OR->value] as $logical) {
                $result = $evaluator->evaluateDefinition([
                    'operator' => $logical,
                    'conditions' => [
                        $condition,
                        ['field' => 'attempt_count', 'operator' => '>=', 'value' => 1],
                    ],
                ]);

                $this->assertInstanceOf(Collection::class, $result);
            }
        }
    }

    public function test_unsupported_condition_operator_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        app(SmartGroupRuleEvaluator::class)->evaluateDefinition([
            'operator' => SmartGroupLogicalOperatorEnum::AND->value,
            'conditions' => [
                ['field' => 'last_score', 'operator' => 'DROP', 'value' => 1],
            ],
        ]);
    }

    private function student(): Student
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::STUDENT->value);

        return Student::query()->create([
            'user_id' => $user->id,
            'external_id' => 'STD-'.$user->id,
            'full_name' => 'Smart Student',
            'status' => 'active',
        ]);
    }
}
