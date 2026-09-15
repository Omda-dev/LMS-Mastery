<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Enums\SmartGroupLogicalOperatorEnum;
use App\Models\Assessment;
use App\Models\AssessmentForm;
use App\Models\AttemptAnswer;
use App\Models\Course;
use App\Models\CrmGroup;
use App\Models\Diploma;
use App\Models\Enrolment;
use App\Models\FormItem;
use App\Models\InstructorScope;
use App\Models\Question;
use App\Models\QuestionVersion;
use App\Models\Student;
use App\Models\Topic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class IntegrationApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_student_can_start_answer_and_submit_an_attempt(): void
    {
        [$studentUser, $student] = $this->createStudent();
        [$assessment, $formItem] = $this->publishedAssessmentWithItem();

        Sanctum::actingAs($studentUser, ['*']);

        $this->getJson('/api/student/assessments')
            ->assertOk()
            ->assertJsonPath('data.items.0.id', $assessment->id);

        $start = $this->postJson("/api/student/assessments/{$assessment->id}/attempts")
            ->assertCreated()
            ->assertJsonPath('data.state', 'in_progress')
            ->assertJsonPath('data.items.0.id', $formItem->id);

        $attemptId = $start->json('data.id');
        $this->assertNotNull($attemptId);
        $this->assertArrayNotHasKey('answer_key', $start->json('data.items.0') ?? []);

        $this->postJson("/api/student/attempts/{$attemptId}/answers", [
            'form_item_id' => $formItem->id,
            'answer' => ['4'],
        ])
            ->assertOk()
            ->assertJsonPath('data.form_item_id', $formItem->id);

        $this->postJson("/api/student/attempts/{$attemptId}/answers", [
            'form_item_id' => $formItem->id,
            'answer' => '4',
        ])
            ->assertOk()
            ->assertJsonPath('data.form_item_id', $formItem->id);

        $this->postJson("/api/student/attempts/{$attemptId}/submit")
            ->assertOk()
            ->assertJsonPath('data.state', 'submitted');

        $this->assertDatabaseHas('attempt_answers', [
            'attempt_id' => $attemptId,
            'form_item_id' => $formItem->id,
        ]);
    }

    public function test_instructor_can_create_list_and_preview_smart_groups(): void
    {
        [$studentUser, $student] = $this->createStudent();
        [$studentUser2, $student2] = $this->createStudent();
        $instructor = $this->createInstructor();
        $this->grantInstructorScope($instructor, $student);
        $this->grantInstructorScope($instructor, $student2);
        $topic = Topic::query()->create([
            'crm_external_id' => 'TOP-INT',
            'name' => 'Integration Topic',
            'is_active' => true,
        ]);
        \App\Models\MasteryScore::query()->create([
            'student_id' => $student->id,
            'topic_id' => $topic->id,
            'score' => 90,
            'band' => 'strong',
            'confidence' => 0.9,
            'evidence_count' => 5,
            'calculated_at' => now(),
        ]);
        \App\Models\MasteryScore::query()->create([
            'student_id' => $student2->id,
            'topic_id' => $topic->id,
            'score' => 85,
            'band' => 'strong',
            'confidence' => 0.9,
            'evidence_count' => 5,
            'calculated_at' => now(),
        ]);

        Sanctum::actingAs($instructor, ['*']);

        $create = $this->postJson('/api/instructor/smart-groups', [
            'name' => 'High Mastery',
            'purpose' => 'Advanced students',
            'operator' => SmartGroupLogicalOperatorEnum::AND->value,
            'conditions' => [
                [
                    'field' => 'topic_mastery',
                    'topic_id' => $topic->id,
                    'operator' => '>=',
                    'value' => 80,
                ],
            ],
        ])
            ->assertCreated()
            ->assertJsonPath('data.name', 'High Mastery');

        $groupId = $create->json('data.id');

        $this->getJson('/api/instructor/smart-groups')
            ->assertOk()
            ->assertJsonPath('data.items.0.id', $groupId);

        $this->getJson("/api/instructor/smart-groups/{$groupId}")
            ->assertOk()
            ->assertJsonPath('data.id', $groupId);

        $this->postJson('/api/instructor/smart-groups/preview', [
            'group_id' => $groupId,
        ])->assertOk();
    }

    public function test_instructor_grading_queue_is_scoped(): void
    {
        [$studentUser, $student] = $this->createStudent();
        $instructor = $this->createInstructor();
        [$assessment, $formItem] = $this->publishedAssessmentWithItem();

        Sanctum::actingAs($studentUser, ['*']);
        $attemptId = $this->postJson("/api/student/assessments/{$assessment->id}/attempts")->json('data.id');
        $this->postJson("/api/student/attempts/{$attemptId}/answers", [
            'form_item_id' => $formItem->id,
            'answer' => ['wrong'],
        ]);
        $this->postJson("/api/student/attempts/{$attemptId}/submit")->assertOk();

        $answer = AttemptAnswer::query()->where('attempt_id', $attemptId)->first();
        $answer?->update(['grading_status' => 'review_required']);

        Sanctum::actingAs($instructor, ['*']);
        $this->getJson('/api/instructor/grading-queue')
            ->assertOk()
            ->assertJsonPath('data.meta.total', 0);

        $this->grantInstructorScope($instructor, $student);

        $this->getJson('/api/instructor/grading-queue')
            ->assertOk()
            ->assertJsonPath('data.items.0.id', $answer->id);
    }

    private function createStudent(): array
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::STUDENT->value);
        $student = Student::query()->create([
            'user_id' => $user->id,
            'external_id' => 'STD-'.$user->id,
            'full_name' => 'Student '.$user->id,
            'status' => 'active',
        ]);

        return [$user, $student];
    }

    private function createInstructor(): User
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::INSTRUCTOR->value);

        return $user;
    }

    private function publishedAssessmentWithItem(): array
    {
        $creator = User::factory()->create();
        $assessment = Assessment::query()->create([
            'created_by' => $creator->id,
            'title' => 'Integration Quiz',
            'type' => 'graded',
            'status' => 'published',
            'is_graded' => true,
        ]);

        $form = AssessmentForm::query()->create([
            'assessment_id' => $assessment->id,
            'form_index' => 1,
            'version' => '1',
            'deterministic_seed' => 'seed-int',
        ]);

        $topic = Topic::query()->create([
            'crm_external_id' => 'TOP-INT-Q-'.uniqid(),
            'name' => 'Quiz Topic',
            'is_active' => true,
        ]);

        $question = Question::query()->create([
            'topic_id' => $topic->id,
            'source' => 'human_authored',
            'status' => 'approved',
            'difficulty' => 'easy',
            'mark' => 1,
            'language' => 'en',
            'type' => 'single_choice',
            'content' => 'What is 2 + 2?',
        ]);

        $version = QuestionVersion::query()->create([
            'question_id' => $question->id,
            'version' => 1,
            'type' => 'single_choice',
            'answer_key' => ['4'],
            'configuration' => [
                'prompt' => 'What is 2 + 2?',
                'options' => ['2', '3', '4', '5'],
            ],
        ]);

        $formItem = FormItem::query()->create([
            'form_id' => $form->id,
            'question_version_id' => $version->id,
            'position' => 1,
            'option_order_seed' => 'seed-int',
        ]);

        return [$assessment, $formItem];
    }

    private function grantInstructorScope(User $instructor, Student $student): void
    {
        $diploma = Diploma::query()->firstOrCreate(
            ['crm_external_id' => 'DIP-INT-'.$instructor->id],
            ['name' => 'Integration Diploma', 'is_active' => true]
        );
        $course = Course::query()->firstOrCreate(
            ['crm_external_id' => 'CRS-INT-'.$instructor->id],
            ['diploma_id' => $diploma->id, 'name' => 'Integration Course', 'is_active' => true]
        );
        $crmGroup = CrmGroup::query()->firstOrCreate(
            ['crm_external_id' => 'GRP-INT-'.$instructor->id],
            ['course_id' => $course->id, 'name' => 'Integration Group', 'is_active' => true]
        );
        Enrolment::query()->firstOrCreate(
            ['student_id' => $student->id, 'crm_group_id' => $crmGroup->id],
            ['crm_external_id' => 'ENR-INT-'.$student->id, 'status' => 'enrolled']
        );
        InstructorScope::query()->firstOrCreate(
            ['instructor_id' => $instructor->id, 'course_id' => $course->id, 'crm_group_id' => $crmGroup->id]
        );
    }
}
