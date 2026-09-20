<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Jobs\GenerateAssessmentAiBatchJob;
use App\Models\AcademicNode;
use App\Models\AcademicScopeAssignment;
use App\Models\Assessment;
use App\Models\AssessmentAiGenerationTask;
use App\Models\AssessmentBlueprint;
use App\Models\AssessmentForm;
use App\Models\Group;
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

    public function test_force_true_starts_generation_even_when_assessment_is_covered(): void
    {
        Queue::fake();
        $instructor = $this->instructor();
        $assessment = $this->gradedAssessment($instructor, ['easy_count' => 1], ['single_choice' => 1]);
        $this->makeQuestion($assessment, ['status' => 'approved']);
        Sanctum::actingAs($instructor, ['*']);

        $response = $this->postJson("/api/assessments/{$assessment->id}/ai-generation", ['force' => true]);

        $response->assertStatus(202)
            ->assertJsonPath('data.task.status', 'queued');

        $this->assertSame(1, AssessmentAiGenerationTask::query()->count());
        Queue::assertPushed(GenerateAssessmentAiBatchJob::class, 1);
    }

    public function test_group_scoped_reuse_triggers_ai_generation_when_pool_questions_were_used_by_same_group(): void
    {
        Queue::fake();
        $instructor = $this->instructor();

        $groupA = Group::query()->create(['name' => 'Cohort A', 'status' => 'active']);
        $groupB = Group::query()->create(['name' => 'Cohort B', 'status' => 'active']);

        // A single approved question in the question bank for this topic
        $assessment1 = $this->gradedAssessment($instructor, ['easy_count' => 1], ['single_choice' => 1]);
        $question = $this->makeQuestion($assessment1, ['status' => 'approved']);

        // Assessment 1 for Group A has already used this question in a form
        $assessment1->groups()->sync([$groupA->id]);
        $form1 = AssessmentForm::query()->create([
            'assessment_id' => $assessment1->id,
            'form_index' => 1,
            'version' => 'A',
            'status' => 'ready',
        ]);
        $form1->formQuestions()->create([
            'question_id' => $question->id,
            'position' => 1,
            'points' => 1,
            'question_snapshot' => ['type' => 'single_choice', 'difficulty' => 'easy'],
        ]);

        // Assessment 2 is for Group A (same group) -> question is excluded -> uncovered -> starts AI generation
        $assessment2 = $this->gradedAssessment($instructor, ['easy_count' => 1], ['single_choice' => 1]);
        $assessment2->groups()->sync([$groupA->id]);

        Sanctum::actingAs($instructor, ['*']);

        $this->start($assessment2)
            ->assertStatus(202)
            ->assertJsonPath('data.task.status', 'queued')
            ->assertJsonPath('data.task.initial_required', 1);

        $this->assertSame(1, AssessmentAiGenerationTask::query()->where('assessment_id', $assessment2->id)->count());
        Queue::assertPushed(GenerateAssessmentAiBatchJob::class, 1);

        // In contrast, Assessment 3 is for Group B (different group) -> question is eligible -> fully covered -> no-op
        $assessment3 = $this->gradedAssessment($instructor, ['easy_count' => 1], ['single_choice' => 1]);
        $assessment3->groups()->sync([$groupB->id]);

        $this->start($assessment3)
            ->assertStatus(200)
            ->assertJsonPath('data.task', null)
            ->assertJsonPath('data.covered', true);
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

    // --- Phase 2e Step 2: Prevent Duplicate AI Generation for IN_REVIEW Questions ---

    public function test_missing_requirement_already_represented_by_ai_in_review_question_does_not_create_task(): void
    {
        Queue::fake();
        $instructor = $this->instructor();
        $assessment = $this->gradedAssessment(
            $instructor,
            ['easy_count' => 1, 'medium_count' => 0, 'hard_count' => 0],
            ['open_response' => 1]
        );
        $this->makeQuestion($assessment, [
            'type' => 'open_response',
            'difficulty' => 'easy',
            'source' => 'ai',
            'status' => 'in_review',
            'options' => null,
            'correct_answer' => ['model_answer' => 'Ans'],
        ]);
        Sanctum::actingAs($instructor, ['*']);

        $response = $this->start($assessment);

        $response->assertStatus(200)
            ->assertJsonPath('data.task', null)
            ->assertJsonPath('data.covered', false)
            ->assertJsonPath('data.awaiting_review', true)
            ->assertJsonPath('message', 'All missing requirements have already been generated and are awaiting review in the Question Review queue.');

        $this->assertSame(0, AssessmentAiGenerationTask::query()->count());
        Queue::assertNothingPushed();
    }

    public function test_partial_in_review_coverage_proceeds_generation_for_remaining_missing_requirements(): void
    {
        Queue::fake();
        $instructor = $this->instructor();
        // Blueprint needs 2 Easy Single Choice questions
        $assessment = $this->gradedAssessment(
            $instructor,
            ['easy_count' => 2, 'medium_count' => 0, 'hard_count' => 0],
            ['single_choice' => 2]
        );
        // 1 Easy Single Choice question is in review (AI generated)
        $this->makeQuestion($assessment, [
            'type' => 'single_choice',
            'difficulty' => 'easy',
            'source' => 'ai',
            'status' => 'in_review',
        ]);
        Sanctum::actingAs($instructor, ['*']);

        $response = $this->start($assessment);

        $response->assertStatus(202)
            ->assertJsonPath('data.task.status', 'queued')
            ->assertJsonPath('data.task.initial_required', 1);

        $this->assertSame(1, AssessmentAiGenerationTask::query()->count());
        Queue::assertPushed(GenerateAssessmentAiBatchJob::class, 1);
    }

    public function test_non_ai_in_review_question_does_not_count_towards_awaiting_review(): void
    {
        Queue::fake();
        $instructor = $this->instructor();
        $assessment = $this->gradedAssessment(
            $instructor,
            ['easy_count' => 1, 'medium_count' => 0, 'hard_count' => 0],
            ['single_choice' => 1]
        );
        // Human-authored question in review must NOT be considered AI-generated awaiting review
        $this->makeQuestion($assessment, [
            'type' => 'single_choice',
            'difficulty' => 'easy',
            'source' => 'human',
            'status' => 'in_review',
        ]);
        Sanctum::actingAs($instructor, ['*']);

        $response = $this->start($assessment);

        $response->assertStatus(202)
            ->assertJsonPath('data.task.status', 'queued')
            ->assertJsonPath('data.task.initial_required', 1);

        $this->assertSame(1, AssessmentAiGenerationTask::query()->count());
        Queue::assertPushed(GenerateAssessmentAiBatchJob::class, 1);
    }

    public function test_ai_approved_question_does_not_create_false_awaiting_review_state(): void
    {
        Queue::fake();
        $instructor = $this->instructor();
        $assessment = $this->gradedAssessment(
            $instructor,
            ['easy_count' => 1, 'medium_count' => 0, 'hard_count' => 0],
            ['single_choice' => 1]
        );
        // AI-generated question is already APPROVED -> fully covered, NOT awaiting review
        $this->makeQuestion($assessment, [
            'type' => 'single_choice',
            'difficulty' => 'easy',
            'source' => 'ai',
            'status' => 'approved',
        ]);
        Sanctum::actingAs($instructor, ['*']);

        $response = $this->start($assessment);

        $response->assertStatus(200)
            ->assertJsonPath('data.task', null)
            ->assertJsonPath('data.covered', true)
            ->assertJsonMissing(['data.awaiting_review'])
            ->assertJsonPath('message', 'Every blueprint slot is already covered by approved questions in the Question Bank.');

        $this->assertSame(0, AssessmentAiGenerationTask::query()->count());
        Queue::assertNothingPushed();
    }

    public function test_force_true_bypasses_awaiting_review_and_starts_full_blueprint_generation(): void
    {
        Queue::fake();
        $instructor = $this->instructor();
        $assessment = $this->gradedAssessment(
            $instructor,
            ['easy_count' => 1, 'medium_count' => 0, 'hard_count' => 0],
            ['single_choice' => 1]
        );
        $this->makeQuestion($assessment, [
            'type' => 'single_choice',
            'difficulty' => 'easy',
            'source' => 'ai',
            'status' => 'in_review',
        ]);
        Sanctum::actingAs($instructor, ['*']);

        // Calling with force: true must NOT return awaiting_review
        $response = $this->postJson("/api/assessments/{$assessment->id}/ai-generation", ['force' => true]);

        $response->assertStatus(202)
            ->assertJsonPath('data.task.status', 'queued')
            ->assertJsonPath('data.task.initial_required', 1);

        $this->assertSame(1, AssessmentAiGenerationTask::query()->count());
        Queue::assertPushed(GenerateAssessmentAiBatchJob::class, 1);
    }

    // Bug fix regression: the older, independent-dimension gap service can
    // read `displayRemaining() === 0` ("every blueprint slot is covered")
    // purely because each dimension is satisfied IN AGGREGATE, while the
    // authoritative joint AssessmentCoverageService correctly detects a
    // real, unfilled combinatorial shortfall (a classic Hall's-theorem
    // matching deficiency: two type quotas can only be satisfied by
    // overlapping candidate topics, so satisfying one starves the other,
    // even though each topic slot and each type quota individually looks
    // fully supplied). This was the second half of the original bug report
    // ("Every blueprint slot is covered" shown next to "Failed — 0
    // questions generated") — show() must now report the authoritative,
    // larger figure instead of silently trusting the older model alone.
    public function test_remaining_reflects_the_joint_coverage_model_even_when_the_independent_gap_model_reads_zero(): void
    {
        Queue::fake();
        $instructor = $this->instructor();

        $t1 = $this->topic; // already scoped to $this->diploma in setUp()
        $t2 = Topic::query()->create(['name' => 'T2', 'diploma_node_id' => $this->diploma->id, 'kind' => 'topic', 'status' => 'active', 'display_order' => 2]);
        $t3 = Topic::query()->create(['name' => 'T3', 'diploma_node_id' => $this->diploma->id, 'kind' => 'topic', 'status' => 'active', 'display_order' => 3]);

        $assessment = Assessment::query()->create([
            'title' => 'Conflict Remaining', 'type' => 'course_exam', 'form_count' => 1,
            'created_by' => $instructor->id, 'is_graded' => true, 'status' => 'draft',
        ]);
        $blueprint = AssessmentBlueprint::query()->create(['assessment_id' => $assessment->id, 'total_marks' => 20]);
        foreach ([$t1, $t2, $t3] as $t) {
            $blueprint->rows()->create(['topic_id' => $t->id, 'easy_count' => 1, 'medium_count' => 0, 'hard_count' => 0, 'session_ids' => []]);
        }
        $blueprint->typeCounts()->create(['question_type' => 'single_choice', 'item_count' => 1]);
        $blueprint->typeCounts()->create(['question_type' => 'true_false', 'item_count' => 1]);
        $blueprint->typeCounts()->create(['question_type' => 'multiple_response', 'item_count' => 1]);

        // T1 has one of each type approved; T2 and T3 only have single_choice.
        // Independently: every topic slot has >=1 approved (any type), and
        // every type has >=1 approved (anywhere) — both dimensions read 0
        // missing. Jointly: true_false and multiple_response can BOTH only
        // be routed to T1's one slot, so one of them can never be placed —
        // a real, unfilled shortfall the independent model cannot see.
        $this->makeQuestion($assessment, ['topic_id' => $t1->id, 'type' => 'single_choice']);
        $this->makeQuestion($assessment, ['topic_id' => $t1->id, 'type' => 'true_false']);
        $this->makeQuestion($assessment, ['topic_id' => $t1->id, 'type' => 'multiple_response']);
        $this->makeQuestion($assessment, ['topic_id' => $t2->id, 'type' => 'single_choice']);
        $this->makeQuestion($assessment, ['topic_id' => $t3->id, 'type' => 'single_choice']);

        Sanctum::actingAs($instructor, ['*']);

        // Confirm the premise: the older model alone would say "covered".
        $gap = app(\App\Services\Assessment\AssessmentGenerationGapService::class)->compute($assessment);
        $this->assertSame(0, $gap->displayRemaining());

        // The authoritative joint model disagrees, and show()/start() must
        // surface that, not the older model's falsely-optimistic zero.
        $coverage = app(\App\Services\Assessment\AssessmentCoverageService::class)->compute($assessment);
        $this->assertFalse($coverage['is_covered']);
        $this->assertGreaterThan(0, $coverage['summary']['total_missing']);

        // Generation must actually work for this scenario (the
        // planFromConflicts() fix), not fail with 0 questions generated —
        // and the freshly-created task's own `remaining` must already
        // reflect the authoritative figure, not the older model's zero.
        $response = $this->start($assessment);
        $response->assertStatus(202)
            ->assertJsonPath('data.task.remaining', $coverage['summary']['total_missing']);
        $this->assertSame(1, AssessmentAiGenerationTask::query()->count());
        Queue::assertPushed(GenerateAssessmentAiBatchJob::class, 1);

        // A later poll (show()) — the path the live progress card actually
        // uses while the task runs — must keep reporting it too.
        $this->show($assessment)->assertOk()->assertJsonPath('data.task.remaining', $coverage['summary']['total_missing']);
    }
}
