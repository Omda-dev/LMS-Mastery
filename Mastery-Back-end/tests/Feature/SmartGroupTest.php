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

    public function test_manual_smart_group_creation_and_static_membership_retention(): void
    {
        $admin = $this->academicAdminUser();
        $student1 = $this->student('Alpha');
        $student2 = $this->student('Beta');

        \Laravel\Sanctum\Sanctum::actingAs($admin, ['*']);

        $response = $this->postJson('/api/instructor/smart-groups', [
            'name' => 'Manual Study Group',
            'purpose' => 'Targeted manual cohort',
            'students' => [$student1->id, $student2->id],
        ]);

        $response->assertCreated();
        $groupId = $response->json('data.id');

        $group = \App\Models\MasteryGroup::query()->findOrFail($groupId);
        $this->assertSame(2, $group->smartGroupMemberships()->count());
        $this->assertEqualsCanonicalizing(
            ['manual'],
            $group->smartGroupMemberships()->pluck('source')->unique()->all()
        );

        // Evaluation must keep manual members intact
        app(EvaluateSmartGroup::class)->handle($group, 'manual');
        $this->assertSame(2, $group->fresh()->smartGroupMemberships()->count());
    }

    public function test_automatic_smart_group_requires_at_least_two_matching_students(): void
    {
        $admin = $this->academicAdminUser();
        $topic = $this->topic('Underflow Topic');

        // Only 1 student below 60
        $this->studentWithScore($topic, 45, 'weak', 'Struggler 1');
        // Another student above 60
        $this->studentWithScore($topic, 85, 'strong', 'Achiever 1');

        \Laravel\Sanctum\Sanctum::actingAs($admin, ['*']);

        $response = $this->postJson('/api/instructor/smart-groups', [
            'name' => 'Automatic Remediation Group',
            'purpose' => 'Needs 2 students minimum',
            'topic_id' => $topic->id,
            'operator' => 'AND',
            'conditions' => [
                ['field' => 'topic_mastery', 'topic_id' => $topic->id, 'operator' => '<', 'value' => 60],
            ],
        ]);

        $response->assertStatus(422);
        $response->assertJsonFragment([
            'message' => 'Automatic smart group requires at least 2 matching students.',
        ]);
    }

    public function test_automatic_smart_group_creation_succeeds_with_two_matching_students(): void
    {
        $admin = $this->academicAdminUser();
        $topic = $this->topic('Struggling Topic');

        $s1 = $this->studentWithScore($topic, 40, 'weak', 'Struggler A');
        $s2 = $this->studentWithScore($topic, 55, 'weak', 'Struggler B');
        $this->studentWithScore($topic, 90, 'strong', 'Top Student');

        \Laravel\Sanctum\Sanctum::actingAs($admin, ['*']);

        $response = $this->postJson('/api/instructor/smart-groups', [
            'name' => 'Low Mastery Remediation',
            'purpose' => 'Help students under 60%',
            'topic_id' => $topic->id,
            'operator' => 'AND',
            'conditions' => [
                ['field' => 'topic_mastery', 'topic_id' => $topic->id, 'operator' => '<', 'value' => 60],
            ],
        ]);

        $response->assertCreated();
        $groupId = $response->json('data.id');

        $group = \App\Models\MasteryGroup::query()->findOrFail($groupId);
        $this->assertSame(2, $group->smartGroupMemberships()->count());
        $this->assertEqualsCanonicalizing(
            [$s1->id, $s2->id],
            $group->smartGroupMemberships()->pluck('student_id')->all()
        );
        $this->assertEqualsCanonicalizing(
            ['ai'],
            $group->smartGroupMemberships()->pluck('source')->unique()->all()
        );
    }

    public function test_and_or_logical_operators_evaluation(): void
    {
        $topic = $this->topic('Logic Topic');
        $s1 = $this->studentWithScore($topic, 50, 'weak', 'Student 1');
        $s2 = $this->studentWithScore($topic, 50, 'weak', 'Student 2');

        // Give s1 a submitted attempt
        $assessment = \App\Models\Assessment::query()->create([
            'title' => 'Sample Assessment',
            'type' => 'practice_quiz',
            'total_marks' => 100,
            'passing_marks' => 60,
            'created_by' => $s1->user_id,
        ]);
        $form = \App\Models\AssessmentForm::query()->create([
            'assessment_id' => $assessment->id,
            'form_index' => 1,
            'version' => '1',
            'deterministic_seed' => 'seed-1',
        ]);
        \App\Models\Attempt::query()->create([
            'student_id' => $s1->id,
            'assessment_id' => $assessment->id,
            'form_id' => $form->id,
            'started_at' => now()->subMinute(),
            'score' => 50,
            'submitted_at' => now(),
            'status' => 'completed',
        ]);

        $evaluator = app(SmartGroupRuleEvaluator::class);

        // AND: topic_mastery < 60 AND attempt_count >= 1 -> only s1
        $andResult = $evaluator->evaluateDefinition([
            'operator' => SmartGroupLogicalOperatorEnum::AND->value,
            'conditions' => [
                ['field' => 'topic_mastery', 'topic_id' => $topic->id, 'operator' => '<', 'value' => 60],
                ['field' => 'attempt_count', 'operator' => '>=', 'value' => 1],
            ],
        ], [$s1->id, $s2->id]);
        $this->assertSame([$s1->id], $andResult->values()->all());

        // OR: topic_mastery < 60 OR attempt_count >= 1 -> both s1 and s2
        $orResult = $evaluator->evaluateDefinition([
            'operator' => SmartGroupLogicalOperatorEnum::OR->value,
            'conditions' => [
                ['field' => 'topic_mastery', 'topic_id' => $topic->id, 'operator' => '<', 'value' => 60],
                ['field' => 'attempt_count', 'operator' => '>=', 'value' => 1],
            ],
        ], [$s1->id, $s2->id]);
        $this->assertEqualsCanonicalizing([$s1->id, $s2->id], $orResult->values()->all());
    }

    public function test_mastery_threshold_crossing_removes_remediated_and_adds_struggling_students(): void
    {
        $topic = $this->topic('Threshold Topic');

        // Student A: initially struggling (< 60)
        $studentA = $this->studentWithScore($topic, 50, 'weak', 'Student A');
        // Student B: also struggling (< 60)
        $studentB = $this->studentWithScore($topic, 55, 'weak', 'Student B');
        // Student C: initially mastering (>= 60)
        $studentC = $this->studentWithScore($topic, 80, 'strong', 'Student C');
        // Student M: manual member
        $studentM = $this->student('Manual Student');

        $definition = [
            'operator' => SmartGroupLogicalOperatorEnum::AND->value,
            'conditions' => [
                ['field' => 'topic_mastery', 'topic_id' => $topic->id, 'operator' => '<', 'value' => 60],
            ],
        ];

        $group = app(CreateSmartGroup::class)->handle(['name' => 'Threshold Dynamic Group'], $definition);
        $group->update(['status' => \App\Enums\GroupStatus::ACTIVE]);

        // Add manual student
        $group->smartGroupMemberships()->create([
            'student_id' => $studentM->id,
            'source' => 'manual',
            'matched_at' => now(),
        ]);

        // Initial evaluation: adds Student A and Student B as 'ai', preserves Student M as 'manual'
        app(EvaluateSmartGroup::class)->handle($group, 'manual');

        $this->assertEqualsCanonicalizing(
            [$studentA->id, $studentB->id, $studentM->id],
            $group->fresh()->smartGroupMemberships()->pluck('student_id')->all()
        );

        // Student A remediates: score increases to 75 (>= 60)
        $scoreA = MasteryScore::query()->where('student_id', $studentA->id)->where('topic_id', $topic->id)->first();
        $scoreA->update(['score' => 75, 'band' => 'strong']);

        // Student C struggles: score drops to 45 (< 60)
        $scoreC = MasteryScore::query()->where('student_id', $studentC->id)->where('topic_id', $topic->id)->first();
        $scoreC->update(['score' => 45, 'band' => 'weak']);

        // Trigger re-evaluation listener via MasteryScoreChanged
        app(\App\Listeners\ReevaluateSmartGroupsAfterMasteryChanged::class)->handle(
            new \App\Events\MasteryScoreChanged($scoreA)
        );

        $freshMemberships = $group->fresh()->smartGroupMemberships()->get();

        // Student A (>= 60) was removed
        $this->assertFalse($freshMemberships->contains('student_id', $studentA->id));

        // Student C (< 60) was added as 'ai'
        $this->assertTrue($freshMemberships->contains('student_id', $studentC->id));
        $this->assertSame('ai', $freshMemberships->firstWhere('student_id', $studentC->id)->source);

        // Student B (< 60) remains in group as 'ai'
        $this->assertTrue($freshMemberships->contains('student_id', $studentB->id));

        // Student M (manual) remains untouched even without mastery scores
        $this->assertTrue($freshMemberships->contains('student_id', $studentM->id));
        $this->assertSame('manual', $freshMemberships->firstWhere('student_id', $studentM->id)->source);
    }

    public function test_instructor_preview_and_creation_scoped_to_assigned_students(): void
    {
        $instructor = $this->instructorUser();
        $topic = $this->topic('Scoped Topic');

        $inScopeStudent = $this->studentWithScore($topic, 50, 'weak', 'In Scope');
        $outScopeStudent = $this->studentWithScore($topic, 50, 'weak', 'Out of Scope');

        // Assign instructor only to inScopeStudent via group enrollment
        $diploma = \App\Models\AcademicNode::query()->create([
            'level' => 'diploma',
            'title' => 'Web Dev',
            'status' => 'active',
        ]);
        $group = \App\Models\Group::query()->create([
            'name' => 'Cohort A',
            'academic_node_id' => $diploma->id,
            'status' => 'active',
        ]);
        \App\Models\Enrollment::query()->create([
            'group_id' => $group->id,
            'student_id' => $inScopeStudent->id,
            'status' => 'active',
        ]);
        \App\Models\AcademicScopeAssignment::query()->create([
            'user_id' => $instructor->id,
            'diploma_node_id' => $diploma->id,
            'group_id' => $group->id,
        ]);

        \Laravel\Sanctum\Sanctum::actingAs($instructor, ['*']);

        // Preview should only find 1 student (in-scope)
        $previewResponse = $this->postJson('/api/instructor/smart-groups/preview', [
            'operator' => 'AND',
            'conditions' => [
                ['field' => 'topic_mastery', 'topic_id' => $topic->id, 'operator' => '<', 'value' => 60],
            ],
        ]);

        $previewResponse->assertOk();
        $this->assertSame(1, $previewResponse->json('data.matched_count'));
        $this->assertSame([$inScopeStudent->id], $previewResponse->json('data.student_ids'));

        // Attempting to create should fail with 422 because only 1 student is in instructor scope
        $createResponse = $this->postJson('/api/instructor/smart-groups', [
            'name' => 'Scoped Smart Group',
            'operator' => 'AND',
            'conditions' => [
                ['field' => 'topic_mastery', 'topic_id' => $topic->id, 'operator' => '<', 'value' => 60],
            ],
        ]);

        $createResponse->assertStatus(422);
        $createResponse->assertJsonFragment([
            'message' => 'Automatic smart group requires at least 2 matching students.',
        ]);
    }

    public function test_support_tables_models_and_relationships(): void
    {
        $student = $this->student('Support Table Student');

        // 1. DailyPlan & DailyPlanItem
        $plan = \App\Models\DailyPlan::query()->create([
            'student_id' => $student->id,
            'week_start' => now()->startOfWeek()->toDateString(),
            'week_end' => now()->endOfWeek()->toDateString(),
            'available_hours_per_week' => 12.50,
            'total_minutes' => 750,
            'status' => 'active',
        ]);

        $item = \App\Models\DailyPlanItem::query()->create([
            'plan_id' => $plan->id,
            'scheduled_date' => now()->toDateString(),
            'module_id' => 101, // Canonical INT
            'activity_type' => 'practice_exam',
            'duration_minutes' => 45,
            'priority' => 1,
            'reason' => 'Strengthen weak areas',
            'source_exam_id' => 'EXAM-001',
            'status' => 'pending',
            'completed_at' => now(),
        ]);

        $this->assertTrue($plan->student->is($student));
        $this->assertTrue($student->dailyPlans()->first()->is($plan));
        $this->assertTrue($plan->items()->first()->is($item));
        $this->assertTrue($item->plan->is($plan));
        $this->assertSame(101, $item->module_id);

        // 2. SmartGroupPracticeExam
        $group = \App\Models\MasteryGroup::query()->create([
            'name' => 'Practice Group',
            'type' => \App\Enums\GroupType::SMART,
            'status' => \App\Enums\GroupStatus::ACTIVE,
            'source' => 'instructor',
            'created_by' => $student->user_id,
        ]);

        $practiceExam = \App\Models\SmartGroupPracticeExam::query()->create([
            'group_id' => $group->id,
            'practice_exam_id' => 'PRACTICE-EXAM-99',
            'group_aim' => 'Reinforce module 101 concepts',
            'status' => 'draft',
        ]);

        $this->assertTrue($group->practiceExams()->first()->is($practiceExam));
        $this->assertTrue($practiceExam->group->is($group));

        // 3. AssessmentEmbedding
        $embedding = \App\Models\AssessmentEmbedding::query()->create([
            'assessment_id' => 'ASSESS-001',
            'assessment_type' => 'practice_exam',
            'module_id' => '101',
            'content_chunk' => 'Question about calculus limits and differentiation.',
            'metadata' => ['difficulty' => 'normal', 'tags' => ['calculus', 'limits']],
            'embedding' => '['.implode(',', array_fill(0, 1024, '0.01')).']',
        ]);

        $this->assertNotNull($embedding->id);
        $this->assertSame('ASSESS-001', $embedding->assessment_id);
        $this->assertSame(['difficulty' => 'normal', 'tags' => ['calculus', 'limits']], $embedding->metadata);
    }

    private function student(string $name = 'Smart Student'): Student
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::STUDENT->value);

        return Student::query()->create([
            'user_id' => $user->id,
            'external_id' => 'STD-'.$user->id,
            'full_name' => $name,
            'status' => 'active',
        ]);
    }

    private function studentWithScore(Topic $topic, float $score, string $band = 'weak', ?string $name = null): Student
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::STUDENT->value);

        $student = Student::query()->create([
            'user_id' => $user->id,
            'external_id' => 'STD-'.$user->id,
            'full_name' => $name ?? 'Student '.$user->id,
            'status' => 'active',
        ]);

        MasteryScore::query()->create([
            'student_id' => $student->id,
            'topic_id' => $topic->id,
            'score' => $score,
            'band' => $band,
            'confidence' => 0.85,
            'evidence_count' => 5,
            'calculated_at' => now(),
        ]);

        return $student;
    }

    private function instructorUser(): User
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::INSTRUCTOR->value);

        return $user;
    }

    private function academicAdminUser(): User
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value);

        return $user;
    }

    private function topic(string $name = 'Test Topic'): Topic
    {
        return Topic::query()->create([
            'crm_external_id' => 'TOP-'.uniqid(),
            'name' => $name,
            'is_active' => true,
        ]);
    }
}
