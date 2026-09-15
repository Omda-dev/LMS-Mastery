<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Models\Assessment;
use App\Models\AssessmentForm;
use App\Models\Question;
use App\Models\Student;
use App\Models\Topic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * One-attempt-per-student redesign: attempt_limit/result_selection_rule are
 * no longer required from the frontend and default server-side (via the
 * `assessments` table's own column defaults — attempt_limit=1,
 * result_selection_rule='highest') — but the columns, enforcement, and
 * historical data all stay exactly as they were (see
 * AttemptLifecycleService::startOrResume()/applyResultSelection(), both
 * unmodified by this redesign).
 */
class OneAttemptPerStudentTest extends TestCase
{
    use RefreshDatabase;

    private function academicAdmin(): User
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value);

        return $user;
    }

    private function minimalPayload(array $overrides = []): array
    {
        return array_merge([
            'title' => 'One Attempt Exam',
            'type' => 'course_exam',
            'form_count' => 1,
            'randomize_item_order' => true,
            'randomize_option_order' => true,
            'duration_minutes' => 45,
            'result_release_mode' => 'manual',
        ], $overrides);
    }

    // 1. new assessment defaults to attempt_limit 1
    public function test_new_assessment_defaults_to_attempt_limit_one_without_the_frontend_sending_it(): void
    {
        $admin = $this->academicAdmin();
        Sanctum::actingAs($admin, ['*']);

        $response = $this->postJson('/api/assessments', $this->minimalPayload())->assertCreated();

        $this->assertSame(1, $response->json('data.attempt_limit'));
        $this->assertSame('highest', $response->json('data.result_selection_rule'));

        $this->assertDatabaseHas('assessments', [
            'id' => $response->json('data.id'),
            'attempt_limit' => 1,
            'result_selection_rule' => 'highest',
        ]);
    }

    // API backward compatibility: an old client that still sends these fields is honored.
    public function test_an_old_client_explicitly_sending_attempt_limit_is_still_honored(): void
    {
        $admin = $this->academicAdmin();
        Sanctum::actingAs($admin, ['*']);

        $response = $this->postJson('/api/assessments', $this->minimalPayload([
            'attempt_limit' => 3,
            'result_selection_rule' => 'latest',
        ]))->assertCreated();

        $this->assertSame(3, $response->json('data.attempt_limit'));
        $this->assertSame('latest', $response->json('data.result_selection_rule'));
    }

    // Updating an assessment without resending these fields leaves the existing values untouched.
    public function test_updating_without_attempt_limit_leaves_the_existing_value_untouched(): void
    {
        $admin = $this->academicAdmin();
        Sanctum::actingAs($admin, ['*']);
        $created = $this->postJson('/api/assessments', $this->minimalPayload(['attempt_limit' => 5]))->assertCreated();
        $id = $created->json('data.id');

        $this->putJson("/api/assessments/{$id}", $this->minimalPayload(['title' => 'Renamed']))
            ->assertOk()
            ->assertJsonPath('data.attempt_limit', 5);
    }

    // 4. second attempt is rejected (attempt_limit=1, the new default)
    public function test_second_attempt_is_rejected_under_the_default_limit_of_one(): void
    {
        [$user] = $this->student();
        $assessment = $this->publishedAssessment(); // attempt_limit defaults to 1 (DB column default)
        Sanctum::actingAs($user, ['*']);

        $first = $this->postJson("/api/student/assessments/{$assessment->id}/attempts")->assertCreated();
        $this->postJson('/api/student/attempts/' . $first->json('data.id') . '/submit')->assertOk();

        $this->postJson("/api/student/assessments/{$assessment->id}/attempts")
            ->assertStatus(422)
            ->assertJsonPath('message', 'The configured attempt limit has been reached.');
    }

    // 5. old historical assessments/attempts remain readable
    public function test_old_historical_assessment_with_a_non_default_attempt_limit_remains_readable(): void
    {
        $admin = $this->academicAdmin();
        $assessment = Assessment::create([
            'created_by' => $admin->id,
            'title' => 'Legacy Multi-Attempt Exam',
            'type' => 'course_exam',
            'status' => 'published',
            'is_graded' => true,
            'attempt_limit' => 4,
            'result_selection_rule' => 'first',
            'duration_minutes' => 30,
        ]);
        Sanctum::actingAs($admin, ['*']);

        $items = $this->getJson('/api/assessments')->assertOk()->json('data.items');
        $found = collect($items)->firstWhere('id', $assessment->id);

        $this->assertNotNull($found, 'The legacy assessment must still be listed.');
        $this->assertSame(4, $found['attempt_limit']);
        $this->assertSame('first', $found['result_selection_rule']);
    }

    private function student(): array
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::STUDENT->value);
        $student = Student::query()->create([
            'user_id' => $user->id,
            'external_id' => 'ONE-ATTEMPT-' . $user->id,
            'full_name' => 'One Attempt Student',
            'status' => 'active',
        ]);

        return [$user, $student];
    }

    private function publishedAssessment(): Assessment
    {
        $creator = User::factory()->create();
        $assessment = Assessment::create([
            'created_by' => $creator->id,
            'title' => 'One Attempt Default Exam',
            'type' => 'course_exam',
            'status' => 'published',
            'is_graded' => true,
            'duration_minutes' => 30,
        ]);

        $topic = Topic::create(['name' => 'One Attempt Topic ' . uniqid(), 'is_active' => true]);
        $question = Question::create([
            'created_by' => $creator->id,
            'topic_id' => $topic->id,
            'source' => 'human_authored',
            'status' => 'approved',
            'difficulty' => 'easy',
            'mark' => 2,
            'language' => 'en',
            'type' => 'single_choice',
            'content' => 'One attempt question',
            'options' => ['A', 'B'],
            'correct_answer' => ['B'],
        ]);
        $form = AssessmentForm::create([
            'assessment_id' => $assessment->id,
            'form_index' => 1,
            'version' => '1',
            'deterministic_seed' => 'one-attempt-1',
        ]);
        $form->formQuestions()->create([
            'question_id' => $question->id,
            'position' => 1,
            'question_snapshot' => [
                'content' => 'One attempt question',
                'type' => 'single_choice',
                'options' => ['A', 'B'],
                'answer_key' => ['B'],
                'marks' => 2,
            ],
            'points' => 2,
        ]);

        return $assessment;
    }
}
