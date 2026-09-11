<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Models\Assessment;
use App\Models\AssessmentForm;
use App\Models\Group;
use App\Models\Question;
use App\Models\Student;
use App\Models\Topic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Phase O-1: the Assessment Availability Window.
 *
 * available_from / last_allowed_start gate only NEW attempt starts. Both
 * boundaries are inclusive (now == available_from and now == last_allowed_start
 * are both allowed). An in-progress attempt the student already owns stays
 * resumable regardless of the window, exactly like it already does for
 * Assigned Groups (G-1) membership changes. duration_minutes / expires_at is
 * never clipped to last_allowed_start.
 */
class AssessmentAvailabilityWindowTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ---------------------------------------------------------------
    // Attempt lifecycle
    // ---------------------------------------------------------------

    public function test_assessment_with_both_boundaries_null_remains_startable(): void
    {
        [$user] = $this->student();
        [$assessment] = $this->assembledAssessment();

        Sanctum::actingAs($user, ['*']);

        $this->postJson("/api/student/assessments/{$assessment->id}/attempts")
            ->assertCreated();
    }

    public function test_new_attempt_rejected_before_available_from(): void
    {
        Carbon::setTestNow('2026-09-11 12:00:00');
        [$user, $student] = $this->student();
        [$assessment] = $this->assembledAssessment([
            'available_from' => '2026-09-11 12:30:00',
        ]);

        Sanctum::actingAs($user, ['*']);

        $this->postJson("/api/student/assessments/{$assessment->id}/attempts")
            ->assertStatus(422)
            ->assertJsonPath('message', 'This assessment is not available.');

        $this->assertDatabaseCount('attempts', 0);
    }

    public function test_new_attempt_allowed_exactly_at_available_from(): void
    {
        Carbon::setTestNow('2026-09-11 12:30:00');
        [$user] = $this->student();
        [$assessment] = $this->assembledAssessment([
            'available_from' => '2026-09-11 12:30:00',
        ]);

        Sanctum::actingAs($user, ['*']);

        $this->postJson("/api/student/assessments/{$assessment->id}/attempts")
            ->assertCreated();
    }

    public function test_new_attempt_allowed_inside_the_window(): void
    {
        Carbon::setTestNow('2026-09-11 16:50:00');
        [$user] = $this->student();
        [$assessment] = $this->assembledAssessment([
            'available_from' => '2026-09-11 12:00:00',
            'last_allowed_start' => '2026-09-11 17:00:00',
        ]);

        Sanctum::actingAs($user, ['*']);

        $this->postJson("/api/student/assessments/{$assessment->id}/attempts")
            ->assertCreated();
    }

    public function test_new_attempt_allowed_exactly_at_last_allowed_start(): void
    {
        Carbon::setTestNow('2026-09-11 17:00:00');
        [$user] = $this->student();
        [$assessment] = $this->assembledAssessment([
            'last_allowed_start' => '2026-09-11 17:00:00',
        ]);

        Sanctum::actingAs($user, ['*']);

        $this->postJson("/api/student/assessments/{$assessment->id}/attempts")
            ->assertCreated();
    }

    public function test_new_attempt_rejected_after_last_allowed_start(): void
    {
        Carbon::setTestNow('2026-09-11 17:00:01');
        [$user] = $this->student();
        [$assessment] = $this->assembledAssessment([
            'last_allowed_start' => '2026-09-11 17:00:00',
        ]);

        Sanctum::actingAs($user, ['*']);

        $this->postJson("/api/student/assessments/{$assessment->id}/attempts")
            ->assertStatus(422)
            ->assertJsonPath('message', 'This assessment is not available.');
    }

    public function test_rejected_start_creates_no_attempt_row(): void
    {
        Carbon::setTestNow('2026-09-11 18:00:00');
        [$user] = $this->student();
        [$assessment] = $this->assembledAssessment([
            'last_allowed_start' => '2026-09-11 17:00:00',
        ]);

        Sanctum::actingAs($user, ['*']);

        $this->postJson("/api/student/assessments/{$assessment->id}/attempts")->assertStatus(422);

        $this->assertDatabaseCount('attempts', 0);
    }

    public function test_existing_in_progress_attempt_resumes_after_last_allowed_start_passes(): void
    {
        Carbon::setTestNow('2026-09-11 16:00:00');
        [$user] = $this->student();
        [$assessment] = $this->assembledAssessment([
            'last_allowed_start' => '2026-09-11 17:00:00',
            'duration_minutes' => 90,
        ]);

        Sanctum::actingAs($user, ['*']);

        $started = $this->postJson("/api/student/assessments/{$assessment->id}/attempts")->assertCreated();
        $attemptId = $started->json('data.id');

        Carbon::setTestNow('2026-09-11 17:29:00'); // past last_allowed_start; attempt still in its 90-minute window (expires 17:30)

        $this->postJson("/api/student/assessments/{$assessment->id}/attempts")
            ->assertOk()
            ->assertJsonPath('data.id', $attemptId)
            ->assertJsonPath('data.state', 'in_progress');

        $this->assertDatabaseCount('attempts', 1);
    }

    public function test_existing_in_progress_attempt_resumes_if_available_from_is_pushed_later(): void
    {
        Carbon::setTestNow('2026-09-11 12:00:00');
        [$user] = $this->student();
        [$assessment] = $this->assembledAssessment();

        Sanctum::actingAs($user, ['*']);

        $started = $this->postJson("/api/student/assessments/{$assessment->id}/attempts")->assertCreated();
        $attemptId = $started->json('data.id');

        // Staff pushes Available From into the future, after the attempt started.
        $assessment->update(['available_from' => '2026-09-12 00:00:00']);

        $this->postJson("/api/student/assessments/{$assessment->id}/attempts")
            ->assertOk()
            ->assertJsonPath('data.id', $attemptId)
            ->assertJsonPath('data.state', 'in_progress');
    }

    public function test_timer_remains_started_at_plus_duration_even_past_last_allowed_start(): void
    {
        Carbon::setTestNow('2026-09-11 16:00:00');
        [$user] = $this->student();
        [$assessment] = $this->assembledAssessment([
            'last_allowed_start' => '2026-09-11 16:10:00',
            'duration_minutes' => 60,
        ]);

        Sanctum::actingAs($user, ['*']);

        $started = $this->postJson("/api/student/assessments/{$assessment->id}/attempts")->assertCreated();

        // started_at + 60 minutes = 17:00, well past last_allowed_start (16:10).
        // O-1 must NOT clip expires_at to last_allowed_start.
        $this->assertSame(
            Carbon::parse('2026-09-11 17:00:00')->toISOString(),
            Carbon::parse($started->json('data.expires_at'))->toISOString(),
        );
    }

    public function test_multiple_attempts_new_attempt_before_closing_allowed_after_closing_rejected(): void
    {
        Carbon::setTestNow('2026-09-11 16:00:00');
        [$user] = $this->student();
        [$assessment] = $this->assembledAssessment(['attempt_limit' => 3, 'last_allowed_start' => '2026-09-11 17:00:00']);
        $this->addForm($assessment, 2, 'Second attempt question');

        Sanctum::actingAs($user, ['*']);

        $first = $this->postJson("/api/student/assessments/{$assessment->id}/attempts")->assertCreated();
        $this->postJson('/api/student/attempts/' . $first->json('data.id') . '/submit')->assertOk();

        Carbon::setTestNow('2026-09-11 16:50:00'); // still before closing
        $second = $this->postJson("/api/student/assessments/{$assessment->id}/attempts")->assertCreated();
        $this->postJson('/api/student/attempts/' . $second->json('data.id') . '/submit')->assertOk();

        Carbon::setTestNow('2026-09-11 17:00:01'); // now closed
        $this->postJson("/api/student/assessments/{$assessment->id}/attempts")
            ->assertStatus(422)
            ->assertJsonPath('message', 'This assessment is not available.');

        $this->assertDatabaseCount('attempts', 2);
    }

    public function test_group_restriction_still_wins_even_when_window_is_open(): void
    {
        [$user] = $this->student();
        $assignedGroup = $this->group('Cohort A');
        [$assessment] = $this->assembledAssessment(); // no window restriction at all
        $assessment->groups()->sync([$assignedGroup->id]);
        // $user's student is enrolled nowhere.

        Sanctum::actingAs($user, ['*']);

        $this->postJson("/api/student/assessments/{$assessment->id}/attempts")
            ->assertStatus(422)
            ->assertJsonPath('message', 'This assessment is not available.');

        $this->assertDatabaseCount('attempts', 0);
    }

    public function test_unpublished_assessment_unstartable_even_within_availability_window(): void
    {
        Carbon::setTestNow('2026-09-11 12:00:00');
        [$user] = $this->student();
        [$assessment] = $this->assembledAssessment([
            'status' => 'draft',
            'available_from' => '2026-09-11 00:00:00',
            'last_allowed_start' => '2026-09-12 00:00:00',
        ]);

        Sanctum::actingAs($user, ['*']);

        $this->postJson("/api/student/assessments/{$assessment->id}/attempts")
            ->assertStatus(422)
            ->assertJsonPath('message', 'This assessment is not available.');
    }

    // ---------------------------------------------------------------
    // Management API
    // ---------------------------------------------------------------

    public function test_invalid_window_where_last_allowed_start_precedes_available_from_returns_422(): void
    {
        $academic = $this->academicAdmin();
        Sanctum::actingAs($academic, ['*']);

        $payload = $this->managementPayload([
            'available_from' => '2026-09-11 17:00:00',
            'last_allowed_start' => '2026-09-11 12:00:00',
        ]);

        $this->postJson('/api/assessments', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['last_allowed_start']);

        $this->assertDatabaseCount('assessments', 0);
    }

    public function test_create_persists_availability_fields(): void
    {
        $academic = $this->academicAdmin();
        Sanctum::actingAs($academic, ['*']);

        $payload = $this->managementPayload([
            'available_from' => '2026-09-11 12:00:00',
            'last_allowed_start' => '2026-09-11 17:00:00',
        ]);

        $response = $this->postJson('/api/assessments', $payload)->assertCreated();

        $this->assertTrue(Carbon::parse($response->json('data.available_from'))->eq('2026-09-11 12:00:00'));
        $this->assertTrue(Carbon::parse($response->json('data.last_allowed_start'))->eq('2026-09-11 17:00:00'));
    }

    public function test_edit_persists_updated_availability_fields(): void
    {
        $academic = $this->academicAdmin();
        Sanctum::actingAs($academic, ['*']);

        $created = $this->postJson('/api/assessments', $this->managementPayload())->assertCreated();
        $id = $created->json('data.id');

        $updated = $this->putJson("/api/assessments/{$id}", $this->managementPayload([
            'available_from' => '2026-10-01 09:00:00',
            'last_allowed_start' => '2026-10-01 18:00:00',
        ]))->assertOk();

        $this->assertTrue(Carbon::parse($updated->json('data.available_from'))->eq('2026-10-01 09:00:00'));
        $this->assertTrue(Carbon::parse($updated->json('data.last_allowed_start'))->eq('2026-10-01 18:00:00'));
    }

    public function test_availability_fields_can_be_cleared_back_to_null(): void
    {
        $academic = $this->academicAdmin();
        Sanctum::actingAs($academic, ['*']);

        $created = $this->postJson('/api/assessments', $this->managementPayload([
            'available_from' => '2026-09-11 12:00:00',
            'last_allowed_start' => '2026-09-11 17:00:00',
        ]))->assertCreated();
        $id = $created->json('data.id');

        $cleared = $this->putJson("/api/assessments/{$id}", $this->managementPayload([
            'available_from' => null,
            'last_allowed_start' => null,
        ]))->assertOk();

        $this->assertNull($cleared->json('data.available_from'));
        $this->assertNull($cleared->json('data.last_allowed_start'));
        $this->assertDatabaseHas('assessments', [
            'id' => $id,
            'available_from' => null,
            'last_allowed_start' => null,
        ]);
    }

    // ---------------------------------------------------------------
    // Student resource state
    // ---------------------------------------------------------------

    public function test_student_resource_reports_upcoming_available_and_closed_correctly(): void
    {
        Carbon::setTestNow('2026-09-11 16:00:00');
        [$user] = $this->student();
        [$upcoming] = $this->assembledAssessment(['available_from' => '2026-09-11 20:00:00']);
        [$available] = $this->assembledAssessment(['available_from' => '2026-09-11 12:00:00', 'last_allowed_start' => '2026-09-11 20:00:00']);
        [$closed] = $this->assembledAssessment(['last_allowed_start' => '2026-09-11 10:00:00']);

        Sanctum::actingAs($user, ['*']);

        $response = $this->getJson('/api/student/assessments')->assertOk();
        $items = collect($response->json('data.items'))->keyBy('id');

        $this->assertSame('upcoming', $items[$upcoming->id]['availability_status']);
        $this->assertFalse($items[$upcoming->id]['can_start_new_attempt']);

        $this->assertSame('available', $items[$available->id]['availability_status']);
        $this->assertTrue($items[$available->id]['can_start_new_attempt']);

        $this->assertSame('closed', $items[$closed->id]['availability_status']);
        $this->assertFalse($items[$closed->id]['can_start_new_attempt']);
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    private function student(): array
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::STUDENT->value);
        $student = Student::query()->create([
            'user_id' => $user->id,
            'external_id' => 'AVAIL-' . $user->id,
            'full_name' => 'Availability Student',
            'status' => 'active',
        ]);

        return [$user, $student];
    }

    private function academicAdmin(): User
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value);

        return $user;
    }

    private function group(string $name): Group
    {
        return Group::query()->create(['name' => $name, 'status' => 'active']);
    }

    private function assembledAssessment(array $overrides = []): array
    {
        $creator = User::factory()->create();
        $assessment = Assessment::query()->create([
            'created_by' => $creator->id,
            'title' => 'Availability Window Exam',
            'type' => 'course_exam',
            'status' => 'published',
            'is_graded' => true,
            'attempt_limit' => 1,
            'duration_minutes' => 30,
            ...$overrides,
        ]);
        [$question, $formQuestion] = $this->addForm($assessment, 1, 'Availability window question');

        return [$assessment, $question, $formQuestion];
    }

    private function addForm(Assessment $assessment, int $index, string $content): array
    {
        $topic = Topic::query()->create([
            'crm_external_id' => 'AVAIL-TOPIC-' . uniqid(),
            'name' => 'Availability Topic ' . $index,
            'is_active' => true,
        ]);
        $question = Question::query()->create([
            'created_by' => $assessment->created_by,
            'topic_id' => $topic->id,
            'source' => 'human_authored',
            'status' => 'approved',
            'difficulty' => 'easy',
            'mark' => 2,
            'language' => 'en',
            'type' => 'single_choice',
            'content' => $content,
            'options' => ['A', 'B'],
            'correct_answer' => ['B'],
        ]);
        $form = AssessmentForm::query()->create([
            'assessment_id' => $assessment->id,
            'form_index' => $index,
            'version' => (string) $index,
            'deterministic_seed' => 'availability-' . $index,
        ]);
        $formQuestion = $form->formQuestions()->create([
            'question_id' => $question->id,
            'position' => 1,
            'question_snapshot' => [
                'content' => $content,
                'type' => 'single_choice',
                'options' => ['A', 'B'],
                'answer_key' => ['B'],
                'marks' => 2,
            ],
            'points' => 2,
        ]);

        return [$question, $formQuestion];
    }

    private function managementPayload(array $overrides = []): array
    {
        return array_merge([
            'title' => 'Managed Availability Exam',
            'type' => 'course_exam',
            'form_count' => 1,
            'randomize_item_order' => true,
            'randomize_option_order' => true,
            'duration_minutes' => 45,
            'attempt_limit' => 1,
            'result_selection_rule' => 'highest',
            'result_release_mode' => 'manual',
        ], $overrides);
    }
}
