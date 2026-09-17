<?php

namespace Tests\Feature;

use App\Enums\QuestionDifficulty;
use App\Enums\QuestionStatus;
use App\Enums\QuestionType;
use App\Enums\RoleEnum;
use App\Models\Assessment;
use App\Models\AssessmentForm;
use App\Models\Group;
use App\Models\Question;
use App\Models\Student;
use App\Models\Topic;
use App\Models\User;
use App\Services\Assessment\AssessmentCoverageService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AssessmentCoverageApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, RoleSeeder::class, RolePermissionSeeder::class]);
    }

    private function academicAdmin(): User
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value);

        return $user;
    }

    private function instructor(): User
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::INSTRUCTOR->value);

        return $user;
    }

    private function student(): User
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::STUDENT->value);
        Student::create([
            'user_id' => $user->id,
            'external_id' => 'STU-'.uniqid(),
            'full_name' => 'Test Student',
            'status' => 'active',
        ]);

        return $user;
    }

    private function assessment(User $creator, array $overrides = []): Assessment
    {
        return Assessment::create([
            'title' => 'Coverage Test '.uniqid(),
            'type' => 'course_exam',
            'form_count' => 1,
            'randomize_item_order' => false,
            'randomize_option_order' => false,
            'duration_minutes' => 60,
            'attempt_limit' => 1,
            'result_selection_rule' => 'highest',
            'result_release_mode' => 'manual',
            'created_by' => $creator->id,
            'is_graded' => true,
            'status' => 'draft',
            ...$overrides,
        ]);
    }

    private function question(User $creator, Topic $topic, string $difficulty, string $type, string $status = 'approved', float $defaultPoints = 1): Question
    {
        $answer = match ($type) {
            'single_choice' => ['correct' => 'A'],
            'multiple_response' => ['correct' => ['A', 'B']],
            'true_false' => ['correct' => true],
            'numeric' => ['correct' => 1],
            'code' => ['starter_code' => '', 'rubric' => 'Check correctness.'],
            default => ['model_answer' => 'Model answer.'],
        };
        $options = in_array($type, ['single_choice', 'multiple_response'], true) ? ['A', 'B', 'C'] : null;

        return Question::create([
            'created_by' => $creator->id,
            'topic_id' => $topic->id,
            'type' => $type,
            'difficulty' => $difficulty,
            'language' => 'en',
            'source' => 'human',
            'content' => "Question {$type} {$difficulty} ".uniqid(),
            'options' => $options,
            'correct_answer' => $answer,
            'default_points' => $defaultPoints,
            'mark' => $defaultPoints,
            'status' => $status,
        ]);
    }

    // 1. Fully covered blueprint
    public function test_fully_covered_blueprint_returns_is_covered_true_with_no_gaps(): void
    {
        $admin = $this->academicAdmin();
        $topic = Topic::create(['name' => 'Data Basics']);

        $this->question($admin, $topic, 'easy', 'single_choice');
        $this->question($admin, $topic, 'medium', 'short_answer');

        $assessment = $this->assessment($admin);
        $blueprint = $assessment->blueprint()->create(['total_marks' => 20]);
        $blueprint->rows()->create(['topic_id' => $topic->id, 'easy_count' => 1, 'medium_count' => 1, 'hard_count' => 0]);
        $blueprint->typeCounts()->create(['question_type' => 'single_choice', 'item_count' => 1]);
        $blueprint->typeCounts()->create(['question_type' => 'short_answer', 'item_count' => 1]);

        $service = app(AssessmentCoverageService::class);
        $result = $service->compute($assessment);

        $this->assertTrue($result['is_covered']);
        $this->assertSame(2, $result['total_requested']);
        $this->assertSame(2, $result['total_eligible']);
        $this->assertEmpty($result['gaps']);
        $this->assertSame(0, $result['summary']['total_missing']);
    }

    // 2. Missing difficulty/type joint combination when 1D totals pass
    public function test_missing_difficulty_type_joint_combination_reported_when_1d_totals_pass(): void
    {
        $admin = $this->academicAdmin();
        $topic = Topic::create(['name' => 'Generative AI Overview']);

        // Bank: 5 Easy Single Choice, 5 Hard Short Answer
        for ($i = 0; $i < 5; $i++) {
            $this->question($admin, $topic, 'easy', 'single_choice');
            $this->question($admin, $topic, 'hard', 'short_answer');
        }

        // Blueprint requires: Module 1: Easy = 2. Type counts: Single Choice = 1, Short Answer = 1
        // Independent 1D totals: Easy (5 >= 2), Single Choice (5 >= 1), Short Answer (5 >= 1) all pass!
        // Joint constraint: Easy Short Answer = 0 available, 1 required!
        $assessment = $this->assessment($admin);
        $blueprint = $assessment->blueprint()->create(['total_marks' => 30]);
        $blueprint->rows()->create(['topic_id' => $topic->id, 'easy_count' => 2, 'medium_count' => 0, 'hard_count' => 0]);
        $blueprint->typeCounts()->create(['question_type' => 'single_choice', 'item_count' => 1]);
        $blueprint->typeCounts()->create(['question_type' => 'short_answer', 'item_count' => 1]);

        $service = app(AssessmentCoverageService::class);
        $result = $service->compute($assessment);

        $this->assertFalse($result['is_covered']);
        $this->assertSame(2, $result['total_requested']);
        $this->assertSame(10, $result['total_eligible']);
        $this->assertCount(1, $result['gaps']);

        $gap = $result['gaps'][0];
        $this->assertSame((string) $topic->id, $gap['topic_id']);
        $this->assertSame('Generative AI Overview', $gap['topic_name']);
        $this->assertSame('easy', $gap['difficulty']);
        $this->assertSame('short_answer', $gap['question_type']);
        $this->assertSame(1, $gap['requested']);
        $this->assertSame(0, $gap['available']);
        $this->assertSame(1, $gap['missing']);
    }

    // 3. Same-group previous question is excluded
    public function test_same_group_previous_question_is_excluded_from_coverage(): void
    {
        $admin = $this->academicAdmin();
        $topic = Topic::create(['name' => 'Python Basics']);
        $q1 = $this->question($admin, $topic, 'easy', 'single_choice');

        $groupA = Group::create(['name' => 'Group A', 'status' => 'active']);

        // Assessment 1 for Group A used Q1 in a form
        $assessment1 = $this->assessment($admin);
        $assessment1->groups()->sync([$groupA->id]);
        $form1 = AssessmentForm::create([
            'assessment_id' => $assessment1->id,
            'form_index' => 1,
            'version' => 'A',
            'status' => 'ready',
        ]);
        $form1->formQuestions()->create([
            'question_id' => $q1->id,
            'position' => 1,
            'points' => 1,
            'question_snapshot' => ['type' => 'single_choice', 'difficulty' => 'easy'],
        ]);

        // Assessment 2 for Group A needs 1 easy single_choice
        $assessment2 = $this->assessment($admin);
        $assessment2->groups()->sync([$groupA->id]);
        $blueprint2 = $assessment2->blueprint()->create(['total_marks' => 10]);
        $blueprint2->rows()->create(['topic_id' => $topic->id, 'easy_count' => 1, 'medium_count' => 0, 'hard_count' => 0]);
        $blueprint2->typeCounts()->create(['question_type' => 'single_choice', 'item_count' => 1]);

        $service = app(AssessmentCoverageService::class);
        $result = $service->compute($assessment2);

        $this->assertFalse($result['is_covered']);
        $this->assertTrue($result['group_filter_applied']);
        $this->assertSame(1, $result['excluded_due_to_group_reuse_count']);
        $this->assertSame(0, $result['total_eligible']);
        $this->assertCount(1, $result['gaps']);
        $this->assertSame(1, $result['gaps'][0]['missing']);
    }

    // 4. Different-group previous question remains eligible
    public function test_different_group_previous_question_remains_eligible_in_coverage(): void
    {
        $admin = $this->academicAdmin();
        $topic = Topic::create(['name' => 'Algorithms']);
        $q1 = $this->question($admin, $topic, 'easy', 'single_choice');

        $groupA = Group::create(['name' => 'Group A', 'status' => 'active']);
        $groupB = Group::create(['name' => 'Group B', 'status' => 'active']);

        // Assessment 1 for Group A used Q1
        $assessment1 = $this->assessment($admin);
        $assessment1->groups()->sync([$groupA->id]);
        $form1 = AssessmentForm::create([
            'assessment_id' => $assessment1->id,
            'form_index' => 1,
            'version' => 'A',
            'status' => 'ready',
        ]);
        $form1->formQuestions()->create([
            'question_id' => $q1->id,
            'position' => 1,
            'points' => 1,
            'question_snapshot' => ['type' => 'single_choice', 'difficulty' => 'easy'],
        ]);

        // Assessment 2 for Group B needs 1 easy single_choice
        $assessment2 = $this->assessment($admin);
        $assessment2->groups()->sync([$groupB->id]);
        $blueprint2 = $assessment2->blueprint()->create(['total_marks' => 10]);
        $blueprint2->rows()->create(['topic_id' => $topic->id, 'easy_count' => 1, 'medium_count' => 0, 'hard_count' => 0]);
        $blueprint2->typeCounts()->create(['question_type' => 'single_choice', 'item_count' => 1]);

        $service = app(AssessmentCoverageService::class);
        $result = $service->compute($assessment2);

        $this->assertTrue($result['is_covered']);
        $this->assertSame(0, $result['excluded_due_to_group_reuse_count']);
        $this->assertSame(1, $result['total_eligible']);
        $this->assertEmpty($result['gaps']);
    }

    // 5. Assessment assigned to multiple groups excludes questions used by any assigned group
    public function test_assessment_assigned_to_multiple_groups_excludes_questions_used_by_any_assigned_group(): void
    {
        $admin = $this->academicAdmin();
        $topic = Topic::create(['name' => 'Networking']);
        $q1 = $this->question($admin, $topic, 'easy', 'single_choice');
        $q2 = $this->question($admin, $topic, 'easy', 'single_choice');

        $groupA = Group::create(['name' => 'Group A', 'status' => 'active']);
        $groupB = Group::create(['name' => 'Group B', 'status' => 'active']);

        // Assessment 1 for Group A used Q1
        $assessment1 = $this->assessment($admin);
        $assessment1->groups()->sync([$groupA->id]);
        $form1 = AssessmentForm::create(['assessment_id' => $assessment1->id, 'form_index' => 1, 'version' => 'A', 'status' => 'ready']);
        $form1->formQuestions()->create(['question_id' => $q1->id, 'position' => 1, 'points' => 1, 'question_snapshot' => []]);

        // Assessment 2 for Group B used Q2
        $assessment2 = $this->assessment($admin);
        $assessment2->groups()->sync([$groupB->id]);
        $form2 = AssessmentForm::create(['assessment_id' => $assessment2->id, 'form_index' => 1, 'version' => 'A', 'status' => 'ready']);
        $form2->formQuestions()->create(['question_id' => $q2->id, 'position' => 1, 'points' => 1, 'question_snapshot' => []]);

        // Assessment 3 for Group A + Group B requires 2 questions
        $assessment3 = $this->assessment($admin);
        $assessment3->groups()->sync([$groupA->id, $groupB->id]);
        $blueprint3 = $assessment3->blueprint()->create(['total_marks' => 10]);
        $blueprint3->rows()->create(['topic_id' => $topic->id, 'easy_count' => 2, 'medium_count' => 0, 'hard_count' => 0]);
        $blueprint3->typeCounts()->create(['question_type' => 'single_choice', 'item_count' => 2]);

        $service = app(AssessmentCoverageService::class);
        $result = $service->compute($assessment3);

        $this->assertFalse($result['is_covered']);
        $this->assertSame(2, $result['excluded_due_to_group_reuse_count']);
        $this->assertSame(0, $result['total_eligible']);
        $this->assertSame(2, $result['gaps'][0]['missing']);
    }

    // 6. Ungrouped assessment does not exclude previously used questions
    public function test_ungrouped_assessment_does_not_exclude_previously_used_questions(): void
    {
        $admin = $this->academicAdmin();
        $topic = Topic::create(['name' => 'Databases']);
        $q1 = $this->question($admin, $topic, 'easy', 'single_choice');

        $groupA = Group::create(['name' => 'Group A', 'status' => 'active']);

        // Assessment 1 for Group A used Q1
        $assessment1 = $this->assessment($admin);
        $assessment1->groups()->sync([$groupA->id]);
        $form1 = AssessmentForm::create(['assessment_id' => $assessment1->id, 'form_index' => 1, 'version' => 'A', 'status' => 'ready']);
        $form1->formQuestions()->create(['question_id' => $q1->id, 'position' => 1, 'points' => 1, 'question_snapshot' => []]);

        // Assessment 2 is ungrouped (zero groups)
        $assessment2 = $this->assessment($admin);
        $blueprint2 = $assessment2->blueprint()->create(['total_marks' => 10]);
        $blueprint2->rows()->create(['topic_id' => $topic->id, 'easy_count' => 1, 'medium_count' => 0, 'hard_count' => 0]);
        $blueprint2->typeCounts()->create(['question_type' => 'single_choice', 'item_count' => 1]);

        $service = app(AssessmentCoverageService::class);
        $result = $service->compute($assessment2);

        $this->assertTrue($result['is_covered']);
        $this->assertFalse($result['group_filter_applied']);
        $this->assertSame(0, $result['excluded_due_to_group_reuse_count']);
        $this->assertSame(1, $result['total_eligible']);
        $this->assertEmpty($result['gaps']);
    }

    // 7. Current assessment's own questions are not excluded
    public function test_current_assessments_own_existing_questions_are_not_excluded(): void
    {
        $admin = $this->academicAdmin();
        $topic = Topic::create(['name' => 'Cybersecurity']);
        $q1 = $this->question($admin, $topic, 'easy', 'single_choice');

        $groupA = Group::create(['name' => 'Group A', 'status' => 'active']);

        // Assessment 1 for Group A has a form containing Q1
        $assessment1 = $this->assessment($admin);
        $assessment1->groups()->sync([$groupA->id]);
        $form1 = AssessmentForm::create(['assessment_id' => $assessment1->id, 'form_index' => 1, 'version' => 'A', 'status' => 'ready']);
        $form1->formQuestions()->create(['question_id' => $q1->id, 'position' => 1, 'points' => 1, 'question_snapshot' => []]);

        $blueprint1 = $assessment1->blueprint()->create(['total_marks' => 10]);
        $blueprint1->rows()->create(['topic_id' => $topic->id, 'easy_count' => 1, 'medium_count' => 0, 'hard_count' => 0]);
        $blueprint1->typeCounts()->create(['question_type' => 'single_choice', 'item_count' => 1]);

        // Re-evaluating coverage for Assessment 1 itself must NOT exclude Q1
        $service = app(AssessmentCoverageService::class);
        $result = $service->compute($assessment1);

        $this->assertTrue($result['is_covered']);
        $this->assertSame(0, $result['excluded_due_to_group_reuse_count']);
        $this->assertSame(1, $result['total_eligible']);
    }

    // 8. Non-approved questions are not counted
    public function test_non_approved_questions_are_not_counted_in_coverage(): void
    {
        $admin = $this->academicAdmin();
        $topic = Topic::create(['name' => 'Machine Learning']);

        $this->question($admin, $topic, 'easy', 'single_choice', 'draft');
        $this->question($admin, $topic, 'easy', 'single_choice', 'in_review');
        $this->question($admin, $topic, 'easy', 'single_choice', 'rejected');

        $assessment = $this->assessment($admin);
        $blueprint = $assessment->blueprint()->create(['total_marks' => 10]);
        $blueprint->rows()->create(['topic_id' => $topic->id, 'easy_count' => 1, 'medium_count' => 0, 'hard_count' => 0]);
        $blueprint->typeCounts()->create(['question_type' => 'single_choice', 'item_count' => 1]);

        $service = app(AssessmentCoverageService::class);
        $result = $service->compute($assessment);

        $this->assertFalse($result['is_covered']);
        $this->assertSame(0, $result['total_eligible']);
        $this->assertSame(1, $result['gaps'][0]['missing']);
    }

    // 9. Questions with null type/difficulty/topic are not counted
    public function test_questions_with_null_attributes_are_not_counted(): void
    {
        $admin = $this->academicAdmin();
        $topic = Topic::create(['name' => 'Web Dev']);

        // Null difficulty
        Question::create([
            'created_by' => $admin->id,
            'topic_id' => $topic->id,
            'type' => 'single_choice',
            'difficulty' => null,
            'language' => 'en',
            'source' => 'human',
            'content' => 'Null difficulty',
            'status' => 'approved',
        ]);

        $assessment = $this->assessment($admin);
        $blueprint = $assessment->blueprint()->create(['total_marks' => 10]);
        $blueprint->rows()->create(['topic_id' => $topic->id, 'easy_count' => 1, 'medium_count' => 0, 'hard_count' => 0]);
        $blueprint->typeCounts()->create(['question_type' => 'single_choice', 'item_count' => 1]);

        $service = app(AssessmentCoverageService::class);
        $result = $service->compute($assessment);

        $this->assertFalse($result['is_covered']);
        $this->assertSame(0, $result['total_eligible']);
    }

    // 10. Coverage does not depend on Question Bank default marks
    public function test_coverage_does_not_depend_on_question_bank_default_marks(): void
    {
        $admin = $this->academicAdmin();
        $topic = Topic::create(['name' => 'Cloud Computing']);

        // Question default_points is 99.00
        $this->question($admin, $topic, 'easy', 'single_choice', 'approved', 99);

        // Blueprint total_marks is 2.00
        $assessment = $this->assessment($admin);
        $blueprint = $assessment->blueprint()->create(['total_marks' => 2]);
        $blueprint->rows()->create(['topic_id' => $topic->id, 'easy_count' => 1, 'medium_count' => 0, 'hard_count' => 0]);
        $blueprint->typeCounts()->create(['question_type' => 'single_choice', 'item_count' => 1]);

        $service = app(AssessmentCoverageService::class);
        $result = $service->compute($assessment);

        $this->assertTrue($result['is_covered'], 'QB default marks must not block coverage when difficulty, type, and topic match.');
        $this->assertEmpty($result['gaps']);
    }

    // 11. Exact required count: required 2 / available 2 -> covered
    public function test_exact_required_count_covered_when_available_equals_requested(): void
    {
        $admin = $this->academicAdmin();
        $topic = Topic::create(['name' => 'DevOps']);

        $this->question($admin, $topic, 'easy', 'code');
        $this->question($admin, $topic, 'easy', 'code');

        $assessment = $this->assessment($admin);
        $blueprint = $assessment->blueprint()->create(['total_marks' => 20]);
        $blueprint->rows()->create(['topic_id' => $topic->id, 'easy_count' => 2, 'medium_count' => 0, 'hard_count' => 0]);
        $blueprint->typeCounts()->create(['question_type' => 'code', 'item_count' => 2]);

        $service = app(AssessmentCoverageService::class);
        $result = $service->compute($assessment);

        $this->assertTrue($result['is_covered']);
        $this->assertEmpty($result['gaps']);
    }

    // 12. Exact required count: required 2 / available 1 -> missing 1
    public function test_exact_required_count_reports_missing_one_when_available_is_one(): void
    {
        $admin = $this->academicAdmin();
        $topic = Topic::create(['name' => 'Operating Systems']);

        $this->question($admin, $topic, 'hard', 'numeric');

        $assessment = $this->assessment($admin);
        $blueprint = $assessment->blueprint()->create(['total_marks' => 20]);
        $blueprint->rows()->create(['topic_id' => $topic->id, 'easy_count' => 0, 'medium_count' => 0, 'hard_count' => 2]);
        $blueprint->typeCounts()->create(['question_type' => 'numeric', 'item_count' => 2]);

        $service = app(AssessmentCoverageService::class);
        $result = $service->compute($assessment);

        $this->assertFalse($result['is_covered']);
        $this->assertCount(1, $result['gaps']);
        $this->assertSame(2, $result['gaps'][0]['requested']);
        $this->assertSame(1, $result['gaps'][0]['available']);
        $this->assertSame(1, $result['gaps'][0]['missing']);
    }

    // 13. Multiple topics produce independent exact gap rows
    public function test_multiple_topics_produce_independent_exact_gap_rows(): void
    {
        $admin = $this->academicAdmin();
        $topicA = Topic::create(['name' => 'Frontend Topic']);
        $topicB = Topic::create(['name' => 'Backend Topic']);

        // Satisfy Topic A but leave Topic B empty
        $this->question($admin, $topicA, 'easy', 'single_choice');

        $assessment = $this->assessment($admin);
        $blueprint = $assessment->blueprint()->create(['total_marks' => 20]);
        $blueprint->rows()->create(['topic_id' => $topicA->id, 'easy_count' => 1, 'medium_count' => 0, 'hard_count' => 0]);
        $blueprint->rows()->create(['topic_id' => $topicB->id, 'easy_count' => 0, 'medium_count' => 1, 'hard_count' => 0]);
        $blueprint->typeCounts()->create(['question_type' => 'single_choice', 'item_count' => 1]);
        $blueprint->typeCounts()->create(['question_type' => 'short_answer', 'item_count' => 1]);

        $service = app(AssessmentCoverageService::class);
        $result = $service->compute($assessment);

        $this->assertFalse($result['is_covered']);
        $this->assertCount(1, $result['gaps']);
        $this->assertSame((string) $topicB->id, $result['gaps'][0]['topic_id']);
        $this->assertSame('medium', $result['gaps'][0]['difficulty']);
        $this->assertSame('short_answer', $result['gaps'][0]['question_type']);
        $this->assertSame(1, $result['gaps'][0]['missing']);
    }

    // 14. API endpoint integration and authorization
    public function test_api_coverage_endpoint_authorization_and_response_contract(): void
    {
        $admin = $this->academicAdmin();
        $instructor = $this->instructor();
        $student = $this->student();
        $topic = Topic::create(['name' => 'API Topic']);

        $this->question($admin, $topic, 'easy', 'single_choice');

        $assessment = $this->assessment($admin);
        $blueprint = $assessment->blueprint()->create(['total_marks' => 10]);
        $blueprint->rows()->create(['topic_id' => $topic->id, 'easy_count' => 1, 'medium_count' => 0, 'hard_count' => 0]);
        $blueprint->typeCounts()->create(['question_type' => 'single_choice', 'item_count' => 1]);

        // Unauthenticated request -> 401
        $this->getJson("/api/assessments/{$assessment->id}/coverage")
            ->assertUnauthorized();

        // Student request -> 403
        Sanctum::actingAs($student, ['*']);
        $this->getJson("/api/assessments/{$assessment->id}/coverage")
            ->assertForbidden();

        // Academic Admin -> 200 with structured data
        Sanctum::actingAs($admin, ['*']);
        $response = $this->getJson("/api/assessments/{$assessment->id}/coverage")
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.is_covered', true)
            ->assertJsonPath('data.total_requested', 1)
            ->assertJsonPath('data.total_eligible', 1)
            ->assertJsonPath('data.group_filter_applied', false)
            ->assertJsonStructure([
                'success',
                'data' => [
                    'is_covered',
                    'total_requested',
                    'total_eligible',
                    'group_filter_applied',
                    'excluded_due_to_group_reuse_count',
                    'gaps',
                    'blueprint_breakdown' => [
                        'topic_difficulty',
                        'question_types',
                        'matrix',
                    ],
                    'summary' => [
                        'total_missing',
                        'has_group_exclusions',
                        'assigned_groups_count',
                    ],
                ],
                'message',
            ]);

        // Instructor -> 200
        Sanctum::actingAs($instructor, ['*']);
        $this->getJson("/api/assessments/{$assessment->id}/coverage")
            ->assertOk()
            ->assertJsonPath('success', true);
    }

    // 15. Form count = 1 remains correct
    public function test_form_count_1_remains_correct(): void
    {
        $admin = $this->academicAdmin();
        $topic = Topic::create(['name' => 'Form Count 1 Topic']);
        $this->question($admin, $topic, 'easy', 'single_choice');

        $assessment = $this->assessment($admin, ['form_count' => 1]);
        $blueprint = $assessment->blueprint()->create(['total_marks' => 10]);
        $blueprint->rows()->create(['topic_id' => $topic->id, 'easy_count' => 1, 'medium_count' => 0, 'hard_count' => 0]);
        $blueprint->typeCounts()->create(['question_type' => 'single_choice', 'item_count' => 1]);

        $service = app(AssessmentCoverageService::class);
        $result = $service->compute($assessment);

        $this->assertTrue($result['is_covered']);
        $this->assertSame(1, $result['total_requested']);
        $this->assertSame(1, $result['total_eligible']);
        $this->assertSame(1, $result['summary']['form_count']);
        $this->assertEmpty($result['gaps']);
    }

    // 16. Form count = 2 with enough disjoint questions is covered
    public function test_form_count_2_with_enough_disjoint_questions_is_covered(): void
    {
        $admin = $this->academicAdmin();
        $topic = Topic::create(['name' => 'Form Count 2 Covered Topic']);
        // 2 Easy Short Answer, 2 Easy Single Choice = 4 questions
        $this->question($admin, $topic, 'easy', 'short_answer');
        $this->question($admin, $topic, 'easy', 'short_answer');
        $this->question($admin, $topic, 'easy', 'single_choice');
        $this->question($admin, $topic, 'easy', 'single_choice');

        $assessment = $this->assessment($admin, ['form_count' => 2]);
        $blueprint = $assessment->blueprint()->create(['total_marks' => 20]);
        // Per form: 2 easy items (1 short_answer, 1 single_choice).
        // For 2 forms: 4 distinct questions required!
        $blueprint->rows()->create(['topic_id' => $topic->id, 'easy_count' => 2, 'medium_count' => 0, 'hard_count' => 0]);
        $blueprint->typeCounts()->create(['question_type' => 'short_answer', 'item_count' => 1]);
        $blueprint->typeCounts()->create(['question_type' => 'single_choice', 'item_count' => 1]);

        $service = app(AssessmentCoverageService::class);
        $result = $service->compute($assessment);

        $this->assertTrue($result['is_covered']);
        $this->assertSame(4, $result['total_requested']);
        $this->assertSame(4, $result['total_eligible']);
        $this->assertSame(2, $result['summary']['form_count']);
        $this->assertEmpty($result['gaps']);
        $this->assertSame(0, $result['summary']['total_missing']);
    }

    // 17. Form count = 2 with insufficient disjoint questions is not covered
    public function test_form_count_2_with_insufficient_disjoint_questions_is_not_covered(): void
    {
        $admin = $this->academicAdmin();
        $topic = Topic::create(['name' => 'Form Count 2 Shortage Topic']);
        // Only 2 questions available (enough for 1 form, but NOT for 2 forms)
        $this->question($admin, $topic, 'easy', 'short_answer');
        $this->question($admin, $topic, 'easy', 'single_choice');

        $assessment = $this->assessment($admin, ['form_count' => 2]);
        $blueprint = $assessment->blueprint()->create(['total_marks' => 20]);
        $blueprint->rows()->create(['topic_id' => $topic->id, 'easy_count' => 2, 'medium_count' => 0, 'hard_count' => 0]);
        $blueprint->typeCounts()->create(['question_type' => 'short_answer', 'item_count' => 1]);
        $blueprint->typeCounts()->create(['question_type' => 'single_choice', 'item_count' => 1]);

        $service = app(AssessmentCoverageService::class);
        $result = $service->compute($assessment);

        $this->assertFalse($result['is_covered']);
        $this->assertSame(4, $result['total_requested']);
        $this->assertSame(2, $result['total_eligible']);
        $this->assertSame(2, $result['summary']['form_count']);
        $this->assertSame(2, $result['summary']['total_missing']);
    }

    // 18. Same question cannot satisfy multiple forms
    public function test_same_question_cannot_satisfy_multiple_forms(): void
    {
        $admin = $this->academicAdmin();
        $topic = Topic::create(['name' => 'No Cross Form Reuse']);
        // 1 question available
        $this->question($admin, $topic, 'easy', 'single_choice');

        // Form count = 3, requires 1 item per form -> total demand 3 distinct questions
        $assessment = $this->assessment($admin, ['form_count' => 3]);
        $blueprint = $assessment->blueprint()->create(['total_marks' => 10]);
        $blueprint->rows()->create(['topic_id' => $topic->id, 'easy_count' => 1, 'medium_count' => 0, 'hard_count' => 0]);
        $blueprint->typeCounts()->create(['question_type' => 'single_choice', 'item_count' => 1]);

        $service = app(AssessmentCoverageService::class);
        $result = $service->compute($assessment);

        $this->assertFalse($result['is_covered']);
        $this->assertSame(3, $result['total_requested']);
        $this->assertSame(1, $result['total_eligible']);
        $this->assertSame(2, $result['summary']['total_missing']);
    }

    // 19. Genuine zero-availability joint cell reports exact gap
    public function test_genuine_zero_availability_joint_cell_reports_exact_gap(): void
    {
        $admin = $this->academicAdmin();
        $topic = Topic::create(['name' => 'Zero Availability Topic']);
        // Only Easy Single Choice exists
        $this->question($admin, $topic, 'easy', 'single_choice');

        $assessment = $this->assessment($admin, ['form_count' => 1]);
        $blueprint = $assessment->blueprint()->create(['total_marks' => 10]);
        $blueprint->rows()->create(['topic_id' => $topic->id, 'easy_count' => 1, 'medium_count' => 0, 'hard_count' => 0]);
        // Requires Code, which has 0 questions in the bank
        $blueprint->typeCounts()->create(['question_type' => 'code', 'item_count' => 1]);

        $service = app(AssessmentCoverageService::class);
        $result = $service->compute($assessment);

        $this->assertFalse($result['is_covered']);
        $this->assertCount(1, $result['gaps']);
        $gap = $result['gaps'][0];
        $this->assertSame((string) $topic->id, $gap['topic_id']);
        $this->assertSame('Zero Availability Topic', $gap['topic_name']);
        $this->assertSame('easy', $gap['difficulty']);
        $this->assertSame('code', $gap['question_type']);
        $this->assertSame(1, $gap['requested']);
        $this->assertSame(0, $gap['available']);
        $this->assertSame(1, $gap['missing']);
        $this->assertSame('zero_availability', $gap['reason']);
    }

    // 20. Global type/distribution conflict: service does NOT fabricate an arbitrary joint cell as definitive
    public function test_global_type_distribution_conflict_does_not_fabricate_arbitrary_joint_cell(): void
    {
        $admin = $this->academicAdmin();
        $topicA = Topic::create(['name' => 'Topic A']);
        $topicB = Topic::create(['name' => 'Topic B']);

        // Bank: Topic A has 1 Multiple Response, Topic B has 1 Multiple Response.
        // Single Choice has 0 questions in the entire bank.
        $this->question($admin, $topicA, 'easy', 'multiple_response');
        $this->question($admin, $topicB, 'easy', 'multiple_response');

        // Blueprint requires: Topic A Easy = 1, Topic B Easy = 1
        // Type quotas: Multiple Response = 1, Single Choice = 1
        $assessment = $this->assessment($admin, ['form_count' => 1]);
        $blueprint = $assessment->blueprint()->create(['total_marks' => 20]);
        $blueprint->rows()->create(['topic_id' => $topicA->id, 'easy_count' => 1, 'medium_count' => 0, 'hard_count' => 0]);
        $blueprint->rows()->create(['topic_id' => $topicB->id, 'easy_count' => 1, 'medium_count' => 0, 'hard_count' => 0]);
        $blueprint->typeCounts()->create(['question_type' => 'multiple_response', 'item_count' => 1]);
        $blueprint->typeCounts()->create(['question_type' => 'single_choice', 'item_count' => 1]);

        $service = app(AssessmentCoverageService::class);
        $result = $service->compute($assessment);

        $this->assertFalse($result['is_covered']);
        $this->assertSame(2, $result['total_requested']);
        $this->assertSame(2, $result['total_eligible']);
        $this->assertSame(1, $result['summary']['total_missing']);
        $this->assertSame(1, $result['summary']['combinatorial_missing']);
        $this->assertSame(0, $result['summary']['definitive_missing']);
        $this->assertTrue($result['summary']['has_conflicts']);

        // Crucial invariant: gaps must NOT contain an arbitrary pairing claiming Topic B or Topic A specifically lacks Single Choice
        $this->assertEmpty($result['gaps']);

        // Instead, the global type distribution conflict is captured in conflicts
        $this->assertCount(1, $result['conflicts']);
        $conflict = $result['conflicts'][0];
        $this->assertSame('global_type_distribution', $conflict['reason']);
        $this->assertSame('single_choice', $conflict['question_type']);
        $this->assertSame(1, $conflict['requested']);
        $this->assertSame(0, $conflict['available']);
        $this->assertSame(1, $conflict['missing']);
    }

    // 21. total_eligible ignores approved questions whose types are not in the blueprint
    public function test_total_eligible_ignores_approved_questions_whose_types_are_not_in_blueprint(): void
    {
        $admin = $this->academicAdmin();
        $topic = Topic::create(['name' => 'Type Filter Topic']);

        // Bank has 10 True/False questions and 0 Single Choice / Code questions
        for ($i = 0; $i < 10; $i++) {
            $this->question($admin, $topic, 'easy', 'true_false');
        }

        // Blueprint only requires Single Choice and Code
        $assessment = $this->assessment($admin, ['form_count' => 1]);
        $blueprint = $assessment->blueprint()->create(['total_marks' => 20]);
        $blueprint->rows()->create(['topic_id' => $topic->id, 'easy_count' => 2, 'medium_count' => 0, 'hard_count' => 0]);
        $blueprint->typeCounts()->create(['question_type' => 'single_choice', 'item_count' => 1]);
        $blueprint->typeCounts()->create(['question_type' => 'code', 'item_count' => 1]);

        $service = app(AssessmentCoverageService::class);
        $result = $service->compute($assessment);

        $this->assertFalse($result['is_covered']);
        // total_eligible must be 0, NOT 10, because True/False is not a requested question type!
        $this->assertSame(0, $result['total_eligible']);
        $this->assertSame(2, $result['total_requested']);
        $this->assertSame(2, $result['summary']['total_missing']);
    }
}
