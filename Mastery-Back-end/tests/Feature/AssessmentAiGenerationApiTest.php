<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Jobs\GenerateAssessmentAiBatchJob;
use App\Models\AcademicNode;
use App\Models\AcademicScopeAssignment;
use App\Models\Assessment;
use App\Models\AssessmentAiGenerationTask;
use App\Models\AssessmentBlueprint;
use App\Models\Question;
use App\Models\Topic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * POST/GET/cancel for background batched Assessment Builder AI generation.
 * Every test here fakes the queue (Queue::fake()) — the HTTP layer's job is
 * only to create/read/cancel the durable task row and dispatch (never
 * execute) the batch job; GenerateAssessmentAiBatchJobTest covers the job's
 * own execution behavior.
 */
class AssessmentAiGenerationApiTest extends TestCase
{
    use RefreshDatabase;

    private AcademicNode $diploma;

    private Topic $topic;

    protected function setUp(): void
    {
        parent::setUp();
        config(['question_bank.enabled' => true, 'question_bank.base_url' => 'http://qb.test:8002']);

        $this->diploma = AcademicNode::query()->create(['level' => 'diploma', 'title' => 'AI', 'status' => 'active']);
        $this->topic = Topic::query()->create([
            'name' => 'Generative AI Overview', 'diploma_node_id' => $this->diploma->id,
            'kind' => 'topic', 'status' => 'active', 'display_order' => 1,
        ]);
    }

    private function instructor(bool $scoped = true): User
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::INSTRUCTOR->value);
        if ($scoped) {
            AcademicScopeAssignment::query()->create(['user_id' => $user->id, 'diploma_node_id' => $this->diploma->id, 'group_id' => null]);
        }

        return $user;
    }

    private function gradedAssessment(User $creator, array $rowOverrides = [], array $typeCounts = ['single_choice' => 15]): Assessment
    {
        $assessment = Assessment::query()->create([
            'title' => 'Course Exam', 'type' => 'course_exam', 'form_count' => 1,
            'randomize_item_order' => true, 'randomize_option_order' => true,
            'duration_minutes' => 60, 'attempt_limit' => 1,
            'result_selection_rule' => 'highest', 'result_release_mode' => 'manual',
            'created_by' => $creator->id, 'is_graded' => true, 'status' => 'draft',
        ]);
        $blueprint = AssessmentBlueprint::query()->create(['assessment_id' => $assessment->id, 'total_marks' => 60]);
        $blueprint->rows()->create(array_merge([
            'topic_id' => $this->topic->id, 'easy_count' => 15, 'medium_count' => 0, 'hard_count' => 0, 'session_ids' => [],
        ], $rowOverrides));
        foreach ($typeCounts as $type => $count) {
            $blueprint->typeCounts()->create(['question_type' => $type, 'item_count' => $count]);
        }

        return $assessment;
    }

    private function makeQuestion(Assessment $assessment, array $overrides = []): Question
    {
        return Question::create(array_merge([
            'created_by' => $assessment->created_by,
            'topic_id' => $this->topic->id,
            'type' => 'single_choice',
            'difficulty' => 'easy',
            'language' => 'en',
            'source' => 'human',
            'content' => 'Q',
            'options' => ['A', 'B'],
            'correct_answer' => ['correct' => 'A'],
            'mark' => 1,
            'default_points' => 1,
            'status' => 'approved',
        ], $overrides));
    }

    private function start(Assessment $assessment)
    {
        return $this->postJson("/api/assessments/{$assessment->id}/ai-generation");
    }

    private function show(Assessment $assessment)
    {
        return $this->getJson("/api/assessments/{$assessment->id}/ai-generation");
    }

    private function cancel(Assessment $assessment)
    {
        return $this->postJson("/api/assessments/{$assessment->id}/ai-generation/cancel");
    }

    // 1 + 2. start endpoint returns immediately with a queued task, and the job is dispatched (not executed)
    public function test_start_returns_immediately_with_a_queued_task_and_dispatches_the_job(): void
    {
        Queue::fake();
        $instructor = $this->instructor();
        $assessment = $this->gradedAssessment($instructor);
        Sanctum::actingAs($instructor, ['*']);

        $this->start($assessment)
            ->assertStatus(202)
            ->assertJsonPath('data.task.status', 'queued')
            ->assertJsonPath('data.task.initial_required', 15)
            ->assertJsonPath('data.task.generated', 0);

        $this->assertSame(1, AssessmentAiGenerationTask::query()->count());
        Queue::assertPushed(GenerateAssessmentAiBatchJob::class, 1);
    }

    // 3. duplicate start returns the same active task
    public function test_duplicate_start_returns_the_existing_active_task(): void
    {
        Queue::fake();
        $instructor = $this->instructor();
        $assessment = $this->gradedAssessment($instructor);
        Sanctum::actingAs($instructor, ['*']);

        $first = $this->start($assessment)->assertStatus(202)->json('data.task.id');
        $second = $this->start($assessment)->assertStatus(200)->json('data.task.id');

        $this->assertSame($first, $second);
        $this->assertSame(1, AssessmentAiGenerationTask::query()->count());
        Queue::assertPushed(GenerateAssessmentAiBatchJob::class, 1);
    }

    // 4. unauthorized user rejected
    public function test_unauthorized_user_cannot_start(): void
    {
        Queue::fake();
        $owner = $this->instructor();
        $assessment = $this->gradedAssessment($owner);

        $other = $this->instructor();
        Sanctum::actingAs($other, ['*']);
        $this->start($assessment)->assertForbidden();

        $student = User::factory()->create();
        $student->assignRole(RoleEnum::STUDENT->value);
        Sanctum::actingAs($student, ['*']);
        $this->start($assessment)->assertForbidden();

        $this->assertSame(0, AssessmentAiGenerationTask::query()->count());
        Queue::assertNothingPushed();
    }

    // 5. invalid/incomplete blueprint rejected server-side
    public function test_incomplete_blueprint_is_rejected(): void
    {
        Queue::fake();
        $instructor = $this->instructor();
        // type total (99) != row total (15) -> BlueprintInspector::reasons() fails
        $assessment = $this->gradedAssessment($instructor, [], ['single_choice' => 99]);
        Sanctum::actingAs($instructor, ['*']);

        $this->start($assessment)
            ->assertStatus(422)
            ->assertJsonPath('errors.reason', 'incomplete_blueprint');

        $this->assertSame(0, AssessmentAiGenerationTask::query()->count());
        Queue::assertNothingPushed();
    }

    public function test_ungraded_assessment_is_rejected(): void
    {
        Queue::fake();
        $instructor = $this->instructor();
        $assessment = $this->gradedAssessment($instructor);
        $assessment->update(['is_graded' => false, 'type' => 'practice_quiz']);
        Sanctum::actingAs($instructor, ['*']);

        $this->start($assessment)->assertStatus(422)->assertJsonPath('errors.reason', 'not_graded');
        Queue::assertNothingPushed();
    }

    // 6. no generation needed returns a safe no-op, without creating a task
    public function test_fully_covered_blueprint_returns_a_no_op_without_creating_a_task(): void
    {
        Queue::fake();
        $instructor = $this->instructor();
        $assessment = $this->gradedAssessment($instructor, ['easy_count' => 1], ['single_choice' => 1]);
        $this->makeQuestion($assessment, ['status' => 'approved']);
        Sanctum::actingAs($instructor, ['*']);

        $this->start($assessment)
            ->assertStatus(200)
            ->assertJsonPath('data.task', null);

        $this->assertSame(0, AssessmentAiGenerationTask::query()->count());
        Queue::assertNothingPushed();
    }

    // 7. progress survives separate HTTP requests
    public function test_progress_survives_separate_http_requests(): void
    {
        Queue::fake();
        $instructor = $this->instructor();
        $assessment = $this->gradedAssessment($instructor);
        Sanctum::actingAs($instructor, ['*']);

        $taskId = $this->start($assessment)->json('data.task.id');

        $this->show($assessment)
            ->assertOk()
            ->assertJsonPath('data.task.id', $taskId)
            ->assertJsonPath('data.task.status', 'queued')
            ->assertJsonPath('data.task.remaining', 15)
            ->assertJsonStructure(['data' => ['quota' => ['limit', 'used', 'remaining', 'reset_in_seconds']]]);
    }

    // 8. live remaining reflects bank changes made after the task started
    public function test_live_remaining_reflects_bank_changes_between_polls(): void
    {
        Queue::fake();
        $instructor = $this->instructor();
        $assessment = $this->gradedAssessment($instructor);
        Sanctum::actingAs($instructor, ['*']);
        $this->start($assessment)->assertStatus(202);

        $this->show($assessment)->assertJsonPath('data.task.remaining', 15);

        // An approved question appears from an entirely unrelated source
        // (manual authoring, a reviewer approval, another generation path).
        $this->makeQuestion($assessment, ['status' => 'approved']);
        $this->makeQuestion($assessment, ['status' => 'approved']);

        $this->show($assessment)->assertJsonPath('data.task.remaining', 13);
    }

    // 9. next_batch_in_seconds is correct
    public function test_next_batch_in_seconds_reflects_the_stored_timestamp(): void
    {
        Queue::fake();
        $instructor = $this->instructor();
        $assessment = $this->gradedAssessment($instructor);
        Sanctum::actingAs($instructor, ['*']);
        $taskId = $this->start($assessment)->json('data.task.id');

        AssessmentAiGenerationTask::query()->whereKey($taskId)->update([
            'status' => 'waiting_for_quota',
            'next_batch_at' => now()->addSeconds(42),
        ]);

        $seconds = $this->show($assessment)->json('data.task.next_batch_in_seconds');
        $this->assertGreaterThan(35, $seconds);
        $this->assertLessThanOrEqual(42, $seconds);
    }

    // 10 + 11 + 12. cancellation persists, blocks progress, and never touches already-generated questions
    public function test_cancel_marks_the_task_cancelled_and_persists(): void
    {
        Queue::fake();
        $instructor = $this->instructor();
        $assessment = $this->gradedAssessment($instructor);
        Sanctum::actingAs($instructor, ['*']);
        $taskId = $this->start($assessment)->json('data.task.id');

        // Already-generated-by-this-task questions must survive cancellation.
        $generated = $this->makeQuestion($assessment, ['status' => 'draft', 'source' => 'ai']);
        AssessmentAiGenerationTask::query()->whereKey($taskId)->update(['generated_count' => 1]);

        $this->cancel($assessment)
            ->assertOk()
            ->assertJsonPath('data.task.status', 'cancelled');

        $task = AssessmentAiGenerationTask::query()->findOrFail($taskId);
        $this->assertSame('cancelled', $task->status->value);
        $this->assertNotNull($task->cancelled_at);
        $this->assertNull($task->next_batch_at);

        // Persists across a separate request.
        $this->show($assessment)->assertJsonPath('data.task.status', 'cancelled');

        // The generated draft question is untouched.
        $this->assertNotNull($generated->fresh());
        $this->assertSame('draft', $generated->fresh()->status->value);
    }

    public function test_cancel_without_an_active_task_is_rejected(): void
    {
        Queue::fake();
        $instructor = $this->instructor();
        $assessment = $this->gradedAssessment($instructor);
        Sanctum::actingAs($instructor, ['*']);

        $this->cancel($assessment)->assertStatus(404)->assertJsonPath('errors.reason', 'no_active_task');
    }

    public function test_cancel_requires_the_same_authorization_as_start(): void
    {
        Queue::fake();
        $owner = $this->instructor();
        $assessment = $this->gradedAssessment($owner);
        Sanctum::actingAs($owner, ['*']);
        $this->start($assessment)->assertStatus(202);

        $other = $this->instructor();
        Sanctum::actingAs($other, ['*']);
        $this->cancel($assessment)->assertForbidden();
        $this->show($assessment)->assertForbidden();
    }

    // Two users starting generation on two different assessments never share a task.
    public function test_two_users_have_independent_tasks(): void
    {
        Queue::fake();
        $userA = $this->instructor();
        $userB = $this->instructor();
        $assessmentA = $this->gradedAssessment($userA);
        $assessmentB = $this->gradedAssessment($userB);

        Sanctum::actingAs($userA, ['*']);
        $taskA = $this->start($assessmentA)->assertStatus(202)->json('data.task.id');

        Sanctum::actingAs($userB, ['*']);
        $taskB = $this->start($assessmentB)->assertStatus(202)->json('data.task.id');

        $this->assertNotSame($taskA, $taskB);
        Queue::assertPushed(GenerateAssessmentAiBatchJob::class, 2);
    }
}
