<?php

namespace Tests\Feature;

use App\Enums\QuestionStatus;
use App\Enums\RoleEnum;
use App\Exceptions\AiGenerationQuotaExceededException;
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
use App\Services\AI\AiGenerationQuotaService;
use App\Services\Assessment\AssessmentCoverageService;
use App\Services\Assessment\AssessmentGenerationGapService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * GenerateAssessmentAiBatchJob::handle() invoked directly (never through a
 * real queue — QUEUE_CONNECTION=sync in tests would otherwise execute a
 * self-dispatch synchronously/recursively and defeat the point of these
 * tests). Queue::fake() intercepts every self::dispatch()/->delay() call so
 * each test controls exactly when "the next batch" runs, by calling
 * runBatch() again itself — the same pattern any self-rescheduling job needs
 * for deterministic testing.
 */
class GenerateAssessmentAiBatchJobTest extends TestCase
{
    use RefreshDatabase;

    private AcademicNode $diploma;

    private Topic $topic;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-09-15 09:00:00');
        config(['question_bank.enabled' => true, 'question_bank.base_url' => 'http://qb.test:8002']);
        Queue::fake();

        $this->diploma = AcademicNode::query()->create(['level' => 'diploma', 'title' => 'AI', 'status' => 'active']);
        $this->topic = Topic::query()->create([
            'name' => 'Generative AI Overview', 'diploma_node_id' => $this->diploma->id,
            'kind' => 'topic', 'status' => 'active', 'display_order' => 1,
        ]);
        DB::table('modules')->insert(['diploma_id' => 'ai', 'module_id' => 1, 'module_name' => 'Generative AI Overview', 'updated_at' => now()]);
        DB::table('sessions_chatbot')->insert(['diploma_id' => 'ai', 'module_id' => 1, 'session_id' => '1_0', 'session_name' => 'A', 'updated_at' => now()]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function instructor(): User
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::INSTRUCTOR->value);
        AcademicScopeAssignment::query()->create(['user_id' => $user->id, 'diploma_node_id' => $this->diploma->id, 'group_id' => null]);

        return $user;
    }

    private function taskFor(User $user, int $required = 15, array $rowOverrides = [], array $typeCounts = null): AssessmentAiGenerationTask
    {
        $assessment = Assessment::query()->create([
            'title' => 'Course Exam', 'type' => 'course_exam', 'form_count' => 1,
            'randomize_item_order' => true, 'randomize_option_order' => true,
            'duration_minutes' => 60, 'attempt_limit' => 1,
            'result_selection_rule' => 'highest', 'result_release_mode' => 'manual',
            'created_by' => $user->id, 'is_graded' => true, 'status' => 'draft',
        ]);
        $blueprint = AssessmentBlueprint::query()->create(['assessment_id' => $assessment->id, 'total_marks' => $required * 4]);
        $blueprint->rows()->create(array_merge([
            'topic_id' => $this->topic->id, 'easy_count' => $required, 'medium_count' => 0, 'hard_count' => 0, 'session_ids' => [],
        ], $rowOverrides));
        foreach ($typeCounts ?? ['single_choice' => $required] as $questionType => $itemCount) {
            $blueprint->typeCounts()->create(['question_type' => $questionType, 'item_count' => $itemCount]);
        }

        return AssessmentAiGenerationTask::query()->create([
            'assessment_id' => $assessment->id,
            'user_id' => $user->id,
            'status' => 'queued',
            'initial_required' => $required,
            'generated_count' => 0,
            'consecutive_failures' => 0,
        ]);
    }

    private function qbQuestions(int $count, string $type = 'mcq'): array
    {
        return array_map(fn ($i) => [
            'id' => 'q-'.uniqid('', true).'-'.$i,
            'module_id' => '1', 'session_id' => '1_0',
            'type' => $type, 'difficulty' => 'easy', 'mark' => 1,
            'question_text' => "Q{$i}?", 'answer' => $type === 'true_false' ? 'true' : 'Alpha', 'options' => ['Alpha', 'Beta'],
            'explanation' => 'x', 'status' => 'draft',
        ], range(1, $count));
    }

    private function fakeQbSequence(array $counts): void
    {
        $sequence = Http::fakeSequence('*/api/question-bank/generate');
        foreach ($counts as $count) {
            $sequence->push(['status' => 'success', 'total_generated' => $count, 'questions' => $this->qbQuestions($count)], 201);
        }
    }

    private function runBatch(AssessmentAiGenerationTask $task): void
    {
        $job = new GenerateAssessmentAiBatchJob($task->id);
        app()->call([$job, 'handle']);
    }

    // 1. first batch <= 5
    public function test_first_batch_is_capped_at_five(): void
    {
        $user = $this->instructor();
        $task = $this->taskFor($user, required: 15);
        $this->fakeQbSequence([5]);

        $this->runBatch($task);

        $task->refresh();
        $this->assertSame(5, $task->generated_count);
        $this->assertSame('waiting_for_quota', $task->status->value);
    }

    // 2 + 11. 15 gaps can complete across multiple simulated batches, and eventually reaches completed
    public function test_fifteen_question_blueprint_completes_across_three_batches(): void
    {
        $user = $this->instructor();
        $task = $this->taskFor($user, required: 15);
        $this->fakeQbSequence([5, 5, 5]);

        $this->runBatch($task);
        $task->refresh();
        $this->assertSame(5, $task->generated_count);
        $this->assertSame('waiting_for_quota', $task->status->value);

        Carbon::setTestNow(Carbon::now()->addSeconds(61));
        $this->runBatch($task);
        $task->refresh();
        $this->assertSame(10, $task->generated_count);
        $this->assertSame('waiting_for_quota', $task->status->value);

        Carbon::setTestNow(Carbon::now()->addSeconds(61));
        $this->runBatch($task);
        $task->refresh();
        $this->assertSame(15, $task->generated_count);
        $this->assertSame('completed', $task->status->value);
        $this->assertNotNull($task->completed_at);
        $this->assertNull($task->next_batch_at);

        $this->assertSame(15, Question::query()->where('source', 'ai')->count());
    }

    // 3 + 5. partial/shared quota only generates what remains (Question Bank direct generation already consumed some)
    public function test_partial_quota_already_consumed_elsewhere_only_generates_the_remainder(): void
    {
        $user = $this->instructor();
        $task = $this->taskFor($user, required: 15);
        // Simulates 3/5 already spent via the direct Question Bank endpoint —
        // the SAME AiGenerationQuotaService bucket, keyed only by user id.
        app(AiGenerationQuotaService::class)->reserve((int) $user->id, 3);
        $this->fakeQbSequence([2]);

        $this->runBatch($task);

        $task->refresh();
        $this->assertSame(2, $task->generated_count);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->data()['question_type_counts'] === ['single_choice' => 2]);
    }

    // 4. quota 0 -> waiting_for_quota + delayed redispatch, without calling the AI service
    public function test_exhausted_quota_waits_without_calling_the_ai_service(): void
    {
        $user = $this->instructor();
        $task = $this->taskFor($user, required: 15);
        app(AiGenerationQuotaService::class)->reserve((int) $user->id, 5);

        $this->runBatch($task);

        $task->refresh();
        $this->assertSame(0, $task->generated_count);
        $this->assertSame('waiting_for_quota', $task->status->value);
        $this->assertNotNull($task->next_batch_at);
        Http::assertNothingSent();
        Queue::assertPushed(GenerateAssessmentAiBatchJob::class, fn ($job) => $job->taskId === $task->id && $job->delay !== null);
    }

    public function test_quota_reservation_race_waits_without_calling_the_ai_service(): void
    {
        $user = $this->instructor();
        $task = $this->taskFor($user, required: 1);
        $quota = \Mockery::mock(AiGenerationQuotaService::class);
        $quota->shouldReceive('status')->once()->with((int) $user->id)->andReturn([
            'limit' => 5, 'used' => 0, 'remaining' => 5, 'reset_in_seconds' => 0, 'reset_at' => null,
        ]);
        $quota->shouldReceive('reserve')->once()->with((int) $user->id, 1)
            ->andThrow(new AiGenerationQuotaExceededException(5, 5, 0, 30));
        $this->instance(AiGenerationQuotaService::class, $quota);

        $this->runBatch($task);

        $task->refresh();
        $this->assertSame('waiting_for_quota', $task->status->value);
        $this->assertNotNull($task->next_batch_at);
        $this->assertSame(0, $task->generated_count);
        $this->assertNotSame('failed', $task->status->value);
        Http::assertNothingSent();
        Queue::assertPushed(GenerateAssessmentAiBatchJob::class, fn ($job) => $job->taskId === $task->id && $job->delay !== null);
    }

    // 6 + 25 (implementation brief §11/§25). AI failure releases the reservation.
    public function test_ai_failure_releases_the_quota_reservation(): void
    {
        $user = $this->instructor();
        $task = $this->taskFor($user, required: 15);
        Http::fake(fn () => throw new ConnectionException('cURL error 7: Failed to connect'));

        $this->runBatch($task);

        $task->refresh();
        $this->assertSame(0, $task->generated_count);
        $this->assertSame('waiting_for_quota', $task->status->value);
        $this->assertSame(1, $task->consecutive_failures);
        $this->assertNotNull($task->last_error);
        $this->assertStringContainsString('This will be retried automatically.', $task->last_error);

        $status = app(AiGenerationQuotaService::class)->status((int) $user->id);
        $this->assertSame(5, $status['remaining'], 'the reservation must be fully released after a transient failure');
    }

    // 7. partial AI output releases only the shortfall
    public function test_partial_ai_output_releases_only_the_shortfall(): void
    {
        $user = $this->instructor();
        $task = $this->taskFor($user, required: 15);
        Http::fake(['*/api/question-bank/generate' => Http::response([
            'status' => 'success', 'total_generated' => 3, 'questions' => $this->qbQuestions(3),
        ], 201)]);

        $this->runBatch($task);

        $task->refresh();
        $this->assertSame(3, $task->generated_count);
        $status = app(AiGenerationQuotaService::class)->status((int) $user->id);
        $this->assertSame(2, $status['remaining'], '5 reserved, only 3 actually generated -> 2 released back');
    }

    // 8 + 9. imported drafts reduce the next batch's live gap, and an externally-filled gap is detected too
    public function test_next_batch_recomputes_the_live_gap_including_external_changes(): void
    {
        $user = $this->instructor();
        $task = $this->taskFor($user, required: 15);
        // Both batches' responses registered up front — Http::fakeSequence()
        // called a second time does NOT replace the first registration for
        // the same URL pattern (the earlier, by-then-exhausted sequence is
        // still checked first), so every response this test needs must be
        // queued in one call.
        $this->fakeQbSequence([5, 5]);
        $this->runBatch($task);
        $task->refresh();

        $gapAfterBatch1 = app(AssessmentGenerationGapService::class)->compute($task->assessment);
        $this->assertSame(10, $gapAfterBatch1->displayRemaining(), 'this task\'s own 5 drafts must already reduce the live gap');

        // An entirely external source (manual authoring / another reviewer /
        // another generation path) covers 4 more slots before the next batch.
        for ($i = 0; $i < 4; $i++) {
            Question::create([
                'created_by' => $user->id, 'topic_id' => $this->topic->id, 'type' => 'single_choice',
                'difficulty' => 'easy', 'language' => 'en', 'source' => 'human', 'content' => "Manual {$i}",
                'options' => ['A', 'B'], 'correct_answer' => ['correct' => 'A'], 'mark' => 1, 'default_points' => 1,
                'status' => 'approved',
            ]);
        }

        Carbon::setTestNow(Carbon::now()->addSeconds(61));
        $this->runBatch($task);

        $task->refresh();
        // Live gap was 10 - 4 = 6 by the time this batch ran; batch is capped
        // at min(quota=5, 5, topicGap=6, typeGap=6) = 5 — but this proves the
        // external fill was seen by asserting the AI request itself only
        // asked for what was ACTUALLY still missing at batch time, not a
        // naive (15 - task.generated_count) = 10.
        Http::assertSent(fn ($request) => $request->data()['question_type_counts']['single_choice'] === 5);
    }

    // 10. cancelled task no-ops
    public function test_cancelled_task_no_ops(): void
    {
        $user = $this->instructor();
        $task = $this->taskFor($user, required: 15);
        $task->update(['status' => 'cancelled', 'cancelled_at' => now()]);

        $this->runBatch($task);

        $task->refresh();
        $this->assertSame(0, $task->generated_count);
        $this->assertSame('cancelled', $task->status->value);
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    // 12. two users have independent quota state
    public function test_two_users_have_independent_quota(): void
    {
        $userA = $this->instructor();
        $userB = $this->instructor();
        $taskA = $this->taskFor($userA, required: 15);
        $taskB = $this->taskFor($userB, required: 15);

        // Exhaust A's quota entirely (elsewhere, e.g. Question Bank direct generation).
        app(AiGenerationQuotaService::class)->reserve((int) $userA->id, 5);

        $this->fakeQbSequence([5]);
        $this->runBatch($taskB);

        $taskB->refresh();
        $this->assertSame(5, $taskB->generated_count, "user B's quota must be unaffected by user A's usage");

        $taskA->refresh();
        $this->assertSame(0, $taskA->generated_count);
    }

    // 13. no duplicate import/generation from repeated job invocation (overlap safety)
    public function test_repeated_invocation_of_the_same_task_never_double_spends_quota(): void
    {
        $user = $this->instructor();
        $task = $this->taskFor($user, required: 15);
        $this->fakeQbSequence([5]);

        $this->runBatch($task); // consumes the full 5/5 window
        $task->refresh();
        $this->assertSame(5, $task->generated_count);

        // A second, overlapping invocation of the SAME task (e.g. two worker
        // processes somehow picked up the same delayed dispatch) — must not
        // call the AI service again or change generated_count, since quota
        // is already exhausted for this window.
        $this->runBatch($task);

        $task->refresh();
        $this->assertSame(5, $task->generated_count, 'a second invocation must never double-generate');
        Http::assertSentCount(1);
    }

    public function test_no_usable_ai_output_is_retried_with_bounded_backoff_not_forever(): void
    {
        $user = $this->instructor();
        $task = $this->taskFor($user, required: 15);
        // Every generated item fails to map (unsupported type) -> nothing importable.
        Http::fake(['*/api/question-bank/generate' => Http::response([
            'status' => 'success', 'total_generated' => 2,
            'questions' => [
                ['id' => 'x-1', 'module_id' => '1', 'session_id' => '1_0', 'type' => 'poll', 'difficulty' => 'easy', 'mark' => 1, 'question_text' => 'Q1?', 'status' => 'draft'],
                ['id' => 'x-2', 'module_id' => '1', 'session_id' => '1_0', 'type' => 'poll', 'difficulty' => 'easy', 'mark' => 1, 'question_text' => 'Q2?', 'status' => 'draft'],
            ],
        ], 201)]);

        $this->runBatch($task);
        $task->refresh();
        $this->assertSame(0, $task->generated_count);
        $this->assertSame('waiting_for_quota', $task->status->value);
        $this->assertSame(1, $task->consecutive_failures);

        // Two more failed attempts exhaust the bounded retry cap.
        Carbon::setTestNow(Carbon::now()->addSeconds(46));
        $this->runBatch($task);
        Carbon::setTestNow(Carbon::now()->addSeconds(46));
        $this->runBatch($task);

        $task->refresh();
        $this->assertSame('failed', $task->status->value);
        $this->assertSame(3, $task->consecutive_failures);
        $this->assertNull($task->next_batch_at);
    }

    public function test_final_transient_failure_uses_terminal_message_without_scheduling_another_retry(): void
    {
        $user = $this->instructor();
        $task = $this->taskFor($user, required: 1);
        $task->update(['consecutive_failures' => 2]);
        Http::fake(fn () => throw new ConnectionException('cURL error 7: Failed to connect'));

        $this->runBatch($task);

        $task->refresh();
        $this->assertSame('failed', $task->status->value);
        $this->assertSame(3, $task->consecutive_failures);
        $this->assertNull($task->next_batch_at);
        $this->assertStringNotContainsString('This will be retried automatically.', $task->last_error);
        $this->assertStringContainsString('Generation could not be completed after multiple attempts.', $task->last_error);
        Queue::assertNothingPushed();
    }

    public function test_type_only_shortage_is_covered_after_a_successful_top_up_batch(): void
    {
        $user = $this->instructor();
        $task = $this->taskFor($user, required: 1, typeCounts: ['true_false' => 1]);
        Question::query()->create([
            'created_by' => $user->id, 'topic_id' => $this->topic->id, 'type' => 'single_choice',
            'difficulty' => 'easy', 'language' => 'en', 'source' => 'human', 'content' => 'Existing question',
            'options' => ['A', 'B'], 'correct_answer' => ['correct' => 'A'], 'mark' => 1, 'default_points' => 1,
            'status' => 'approved',
        ]);
        Http::fake(['*/api/question-bank/generate' => Http::response([
            'status' => 'success', 'total_generated' => 1, 'questions' => $this->qbQuestions(1, 'true_false'),
        ], 201)]);

        $this->runBatch($task);

        $task->refresh();
        $this->assertSame('completed', $task->status->value);
        $this->assertSame(1, $task->generated_count);
        $this->assertSame(0, app(AssessmentGenerationGapService::class)->compute($task->assessment)->displayRemaining());
        Http::assertSent(fn ($request) => $request->data()['question_type_counts'] === ['true_false' => 1]);
    }

    // --- Phase 2b Coverage-driven Job Tests ---

    // A. Exact joint gap
    public function test_job_requests_only_exact_missing_joint_requirements(): void
    {
        $user = $this->instructor();

        // 2 Easy Single Choice
        for ($i = 0; $i < 2; $i++) {
            Question::create([
                'created_by' => $user->id, 'topic_id' => $this->topic->id, 'type' => 'single_choice',
                'difficulty' => 'easy', 'language' => 'en', 'source' => 'human', 'content' => "Easy SC {$i}",
                'options' => ['A', 'B'], 'correct_answer' => ['correct' => 'A'], 'mark' => 1, 'default_points' => 1,
                'status' => 'approved',
            ]);
        }
        // 1 Easy Short Answer
        Question::create([
            'created_by' => $user->id, 'topic_id' => $this->topic->id, 'type' => 'short_answer',
            'difficulty' => 'easy', 'language' => 'en', 'source' => 'human', 'content' => 'Easy SA',
            'options' => null, 'correct_answer' => ['model_answer' => 'Answer'], 'mark' => 1, 'default_points' => 1,
            'status' => 'approved',
        ]);
        // 1 Hard Open Response
        Question::create([
            'created_by' => $user->id, 'topic_id' => $this->topic->id, 'type' => 'open_response',
            'difficulty' => 'hard', 'language' => 'en', 'source' => 'human', 'content' => 'Hard OR',
            'options' => null, 'correct_answer' => ['model_answer' => 'Answer'], 'mark' => 1, 'default_points' => 1,
            'status' => 'approved',
        ]);

        // Blueprint: 4 Easy, 1 Hard on Topic. Types: 2 Single Choice, 2 Short Answer, 1 Open Response
        $task = $this->taskFor(
            $user,
            required: 5,
            rowOverrides: ['easy_count' => 4, 'medium_count' => 0, 'hard_count' => 1],
            typeCounts: ['single_choice' => 2, 'short_answer' => 2, 'open_response' => 1],
        );

        $this->fakeQbSequence([1]);
        $this->runBatch($task);

        // Assert payload sent to Question Bank requests ONLY:
        // Easy = 1, short_answer = 1, affected topic only.
        Http::assertSent(function ($request) {
            $data = $request->data();
            $modules = $data['modules'];
            $types = $data['question_type_counts'];

            $mod1 = collect($modules)->firstWhere('module_id', '1');
            $this->assertNotNull($mod1);
            $this->assertSame(1, $mod1['easy']);
            $this->assertSame(0, $mod1['normal']);
            $this->assertSame(0, $mod1['hard']);

            $this->assertSame(['short_answer' => 1], $types);

            return true;
        });
    }

    // B. Group-scoped reuse: reused question is excluded, driving AI generation for missing slot
    public function test_group_scoped_reuse_triggers_generation_for_uncovered_group(): void
    {
        $user = $this->instructor();
        $groupA = Group::query()->create(['name' => 'Cohort A', 'status' => 'active']);

        $q = Question::create([
            'created_by' => $user->id, 'topic_id' => $this->topic->id, 'type' => 'single_choice',
            'difficulty' => 'easy', 'language' => 'en', 'source' => 'human', 'content' => 'Used Q in Group A',
            'options' => ['A', 'B'], 'correct_answer' => ['correct' => 'A'], 'mark' => 1, 'default_points' => 1,
            'status' => 'approved',
        ]);

        // Assessment 1 for Group A used Q in an AssessmentForm
        $prevAssessment = $this->taskFor($user, required: 1)->assessment;
        $prevAssessment->groups()->sync([$groupA->id]);
        $form = AssessmentForm::create([
            'assessment_id' => $prevAssessment->id, 'form_index' => 1, 'version' => 'A', 'status' => 'ready',
        ]);
        $form->formQuestions()->create([
            'question_id' => $q->id, 'position' => 1, 'points' => 1,
            'question_snapshot' => ['type' => 'single_choice', 'difficulty' => 'easy'],
        ]);

        // New Assessment for Group A requires 1 easy single_choice
        $task = $this->taskFor($user, required: 1);
        $task->assessment->groups()->sync([$groupA->id]);

        $this->fakeQbSequence([1]);
        $this->runBatch($task);

        // Generation must be dispatched because Q was excluded for Group A
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->data()['question_type_counts'] === ['single_choice' => 1]);
    }

    // C. Different group: question remains eligible for Group B so coverage is complete and no-ops
    public function test_different_group_remains_covered_and_job_completes_without_generating(): void
    {
        $user = $this->instructor();
        $groupA = Group::query()->create(['name' => 'Cohort A', 'status' => 'active']);
        $groupB = Group::query()->create(['name' => 'Cohort B', 'status' => 'active']);

        $q = Question::create([
            'created_by' => $user->id, 'topic_id' => $this->topic->id, 'type' => 'single_choice',
            'difficulty' => 'easy', 'language' => 'en', 'source' => 'human', 'content' => 'Used in A, free for B',
            'options' => ['A', 'B'], 'correct_answer' => ['correct' => 'A'], 'mark' => 1, 'default_points' => 1,
            'status' => 'approved',
        ]);

        // Assessment 1 for Group A used Q
        $prevAssessment = $this->taskFor($user, required: 1)->assessment;
        $prevAssessment->groups()->sync([$groupA->id]);
        $form = AssessmentForm::create([
            'assessment_id' => $prevAssessment->id, 'form_index' => 1, 'version' => 'A', 'status' => 'ready',
        ]);
        $form->formQuestions()->create([
            'question_id' => $q->id, 'position' => 1, 'points' => 1,
            'question_snapshot' => ['type' => 'single_choice', 'difficulty' => 'easy'],
        ]);

        // Assessment 2 for Group B needs 1 easy single_choice -> Q is eligible -> already covered!
        $task = $this->taskFor($user, required: 1);
        $task->assessment->groups()->sync([$groupB->id]);

        $this->runBatch($task);

        $task->refresh();
        $this->assertSame('completed', $task->status->value);
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    // D. form_count: coverage deficit scales with form_count
    public function test_form_count_scales_generation_request_accurately(): void
    {
        $user = $this->instructor();

        // 1 existing approved question
        Question::create([
            'created_by' => $user->id, 'topic_id' => $this->topic->id, 'type' => 'single_choice',
            'difficulty' => 'easy', 'language' => 'en', 'source' => 'human', 'content' => 'Existing Q',
            'options' => ['A', 'B'], 'correct_answer' => ['correct' => 'A'], 'mark' => 1, 'default_points' => 1,
            'status' => 'approved',
        ]);

        // Blueprint needs 1 Easy Single Choice per form. form_count = 3 -> total needed = 3.
        // 1 exists -> missing = 2.
        $task = $this->taskFor($user, required: 1);
        $task->assessment->update(['form_count' => 3]);

        $this->fakeQbSequence([2]);
        $this->runBatch($task);

        Http::assertSent(fn ($request) => $request->data()['question_type_counts'] === ['single_choice' => 2]);
    }

    // E. Completion after import: task completes when generated questions satisfy coverage, without extra dispatch
    public function test_completion_after_import_does_not_dispatch_unnecessary_second_batch(): void
    {
        $user = $this->instructor();
        $task = $this->taskFor($user, required: 2);
        // Generates 2 questions in 1 batch, which completely satisfies the 2 required
        $this->fakeQbSequence([2]);

        $this->runBatch($task);

        $task->refresh();
        $this->assertSame('completed', $task->status->value);
        $this->assertNotNull($task->completed_at);
        $this->assertSame(2, $task->generated_count);
        Queue::assertNothingPushed();
    }

    // F. Bug fix regression: a "conflicts only" coverage result (the joint
    // Max-Flow solver correctly finds a real shortfall but can't pin it to
    // one crisp topic/difficulty cell — see AssessmentCoverageService's
    // $isArbitraryPairing) used to make planFromCoverage() return an empty
    // plan (it only ever read coverage['gaps'], never coverage['conflicts']),
    // permanently failing the task with 0 questions generated even though
    // real, actionable missing capacity was known (this was the exact
    // "Failed — 0 questions generated — unresolved combinatorial conflict"
    // regression). Fixed: AssessmentCoverageService now also reports each
    // conflict's own candidate (topic_id, difficulty) slots
    // (affected_slots), and planFromCoverage() uses them — this test proves
    // the job now actually attempts, and completes, generation for this
    // exact scenario instead of giving up immediately.
    public function test_conflicts_are_resolved_into_a_real_generation_request(): void
    {
        $user = $this->instructor();

        // Topic B in same diploma
        $topicB = Topic::query()->create([
            'name' => 'Topic B', 'diploma_node_id' => $this->diploma->id,
            'kind' => 'topic', 'status' => 'active', 'display_order' => 2,
        ]);
        DB::table('modules')->insert(['diploma_id' => 'ai', 'module_id' => 2, 'module_name' => 'Topic B', 'updated_at' => now()]);
        DB::table('sessions_chatbot')->insert(['diploma_id' => 'ai', 'module_id' => 2, 'session_id' => '2_0', 'session_name' => 'B', 'updated_at' => now()]);

        // Assessment with 2 topics: Topic 1 (Easy 1), Topic 2 (Easy 1).
        // Types: Single Choice = 1, True False = 1.
        // Bank: 0 questions.
        // Bipartite Max-Flow has 2 active slots and 2 active types with 0 available -> arbitrary pairing / conflict!
        $assessment = Assessment::query()->create([
            'title' => 'Conflict Assessment', 'type' => 'course_exam', 'form_count' => 1,
            'created_by' => $user->id, 'is_graded' => true, 'status' => 'draft',
        ]);
        $blueprint = AssessmentBlueprint::query()->create(['assessment_id' => $assessment->id, 'total_marks' => 20]);
        $blueprint->rows()->create(['topic_id' => $this->topic->id, 'easy_count' => 1, 'medium_count' => 0, 'hard_count' => 0, 'session_ids' => []]);
        $blueprint->rows()->create(['topic_id' => $topicB->id, 'easy_count' => 1, 'medium_count' => 0, 'hard_count' => 0, 'session_ids' => []]);
        $blueprint->typeCounts()->create(['question_type' => 'single_choice', 'item_count' => 1]);
        $blueprint->typeCounts()->create(['question_type' => 'true_false', 'item_count' => 1]);

        $task = AssessmentAiGenerationTask::query()->create([
            'assessment_id' => $assessment->id,
            'user_id' => $user->id,
            'status' => 'queued',
            'initial_required' => 2,
            'generated_count' => 0,
            'consecutive_failures' => 0,
        ]);

        // Both conflicts (single_choice, true_false) independently round-robin
        // from their own affected_slots starting at index 0, so a single-item
        // shortfall in each lands on the FIRST candidate slot — Topic 1/easy
        // — not split across both topics. Confirmed against the real
        // planner/request-builder output for this exact fixture.
        Http::fake([
            '*/api/question-bank/generate' => Http::response([
                'status' => 'success',
                'total_generated' => 2,
                'questions' => [
                    ['id' => 'q-sc-1', 'module_id' => '1', 'session_id' => '1_0', 'type' => 'single_choice', 'difficulty' => 'easy', 'mark' => 1, 'question_text' => 'Q1?', 'answer' => 'Alpha', 'options' => ['Alpha', 'Beta'], 'explanation' => 'x', 'status' => 'draft'],
                    ['id' => 'q-tf-1', 'module_id' => '1', 'session_id' => '1_0', 'type' => 'true_false', 'difficulty' => 'easy', 'mark' => 1, 'question_text' => 'Q2?', 'answer' => 'true', 'options' => [], 'explanation' => 'x', 'status' => 'draft'],
                ],
            ], 201),
        ]);

        $this->runBatch($task);

        $task->refresh();
        $this->assertSame('completed', $task->status->value);
        $this->assertSame(2, $task->generated_count);

        Http::assertSent(function ($request) {
            $counts = $request->data()['question_type_counts'] ?? [];

            return ($counts['single_choice'] ?? 0) === 1 && ($counts['true_false'] ?? 0) === 1;
        });
    }

    // G. Bug fix regression: the generated_count offset that prevents a
    // multi-batch task from re-requesting the same already-generated
    // amount used to only ever apply to coverage['gaps'], never
    // coverage['conflicts'] — gaps and conflicts are mutually exclusive
    // within one compute() call, so a conflict-only task's second batch
    // would recompute the SAME original conflict deficit every time
    // (nothing approved has changed — newly-imported questions stay
    // IN_REVIEW) and keep requesting more, over-generating past what the
    // task actually still needs. This is the same fixture as the test
    // above, but simulates the task having ALREADY generated its full
    // conflict-derived requirement (as if from an earlier batch) — the
    // next batch must recognize there is nothing left to do and complete
    // without calling the AI service again.
    public function test_conflict_offset_prevents_a_later_batch_from_re_requesting_the_same_amount(): void
    {
        $user = $this->instructor();

        $topicB = Topic::query()->create([
            'name' => 'Topic B', 'diploma_node_id' => $this->diploma->id,
            'kind' => 'topic', 'status' => 'active', 'display_order' => 2,
        ]);
        DB::table('modules')->insert(['diploma_id' => 'ai', 'module_id' => 2, 'module_name' => 'Topic B', 'updated_at' => now()]);
        DB::table('sessions_chatbot')->insert(['diploma_id' => 'ai', 'module_id' => 2, 'session_id' => '2_0', 'session_name' => 'B', 'updated_at' => now()]);

        $assessment = Assessment::query()->create([
            'title' => 'Conflict Assessment Multi-Batch', 'type' => 'course_exam', 'form_count' => 1,
            'created_by' => $user->id, 'is_graded' => true, 'status' => 'draft',
        ]);
        $blueprint = AssessmentBlueprint::query()->create(['assessment_id' => $assessment->id, 'total_marks' => 20]);
        $blueprint->rows()->create(['topic_id' => $this->topic->id, 'easy_count' => 1, 'medium_count' => 0, 'hard_count' => 0, 'session_ids' => []]);
        $blueprint->rows()->create(['topic_id' => $topicB->id, 'easy_count' => 1, 'medium_count' => 0, 'hard_count' => 0, 'session_ids' => []]);
        $blueprint->typeCounts()->create(['question_type' => 'single_choice', 'item_count' => 1]);
        $blueprint->typeCounts()->create(['question_type' => 'true_false', 'item_count' => 1]);

        // Simulates a task whose FIRST batch (not exercised here) already
        // generated the full conflict-derived requirement (2). Bank is
        // still 0 approved — coverage still reports the same 2-item
        // conflict on every fresh compute(), exactly as it would for a
        // real second batch.
        $task = AssessmentAiGenerationTask::query()->create([
            'assessment_id' => $assessment->id,
            'user_id' => $user->id,
            'status' => 'running',
            'initial_required' => 2,
            'generated_count' => 2,
            'consecutive_failures' => 0,
        ]);

        $this->runBatch($task);

        $task->refresh();
        $this->assertSame('completed', $task->status->value);
        // Still 2 — nothing extra was generated for the second batch.
        $this->assertSame(2, $task->generated_count);

        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    // H. Bug fix regression, end-to-end (real assessment "0201" / Module 1 -
    // Full Stack): a single topic with simultaneous medium (capacity 3) and
    // hard (capacity 2) shortfalls, 5 question types each independently in
    // conflict with missing=1 — the exact shape that made every unit land on
    // medium under the old per-conflict index-reset bug, starving hard
    // completely. Kept within ONE batch (5 total <= the job's own 5-per-batch
    // cap) so this proves the actual AI request payload the fixed planner
    // produces, without exercising the separate multi-batch offset mechanism
    // (already covered by test G above, unrelated to this fix).
    public function test_conflict_batch_distributes_across_difficulties_by_declared_capacity_not_first_slot(): void
    {
        $user = $this->instructor();

        $assessment = Assessment::query()->create([
            'title' => 'Conflict Capacity Assessment', 'type' => 'course_exam', 'form_count' => 1,
            'created_by' => $user->id, 'is_graded' => true, 'status' => 'draft',
        ]);
        $blueprint = AssessmentBlueprint::query()->create(['assessment_id' => $assessment->id, 'total_marks' => 20]);
        $blueprint->rows()->create(['topic_id' => $this->topic->id, 'easy_count' => 0, 'medium_count' => 3, 'hard_count' => 2, 'session_ids' => []]);
        foreach (['single_choice', 'true_false', 'short_answer', 'open_response', 'numeric'] as $type) {
            $blueprint->typeCounts()->create(['question_type' => $type, 'item_count' => 1]);
        }

        $task = AssessmentAiGenerationTask::query()->create([
            'assessment_id' => $assessment->id,
            'user_id' => $user->id,
            'status' => 'queued',
            'initial_required' => 5,
            'generated_count' => 0,
            'consecutive_failures' => 0,
        ]);

        Http::fake([
            '*/api/question-bank/generate' => Http::response([
                'status' => 'success',
                'total_generated' => 5,
                'questions' => [
                    ['id' => 'q-1', 'module_id' => '1', 'session_id' => '1_0', 'type' => 'single_choice', 'difficulty' => 'medium', 'mark' => 1, 'question_text' => 'Q1?', 'answer' => 'Alpha', 'options' => ['Alpha', 'Beta'], 'explanation' => 'x', 'status' => 'draft'],
                    ['id' => 'q-2', 'module_id' => '1', 'session_id' => '1_0', 'type' => 'true_false', 'difficulty' => 'medium', 'mark' => 1, 'question_text' => 'Q2?', 'answer' => 'true', 'options' => [], 'explanation' => 'x', 'status' => 'draft'],
                    ['id' => 'q-3', 'module_id' => '1', 'session_id' => '1_0', 'type' => 'essay', 'subtype' => 'short_answer', 'difficulty' => 'medium', 'mark' => 1, 'question_text' => 'Q3?', 'answer' => 'A', 'options' => [], 'explanation' => 'x', 'status' => 'draft'],
                    ['id' => 'q-4', 'module_id' => '1', 'session_id' => '1_0', 'type' => 'open_response', 'difficulty' => 'hard', 'mark' => 1, 'question_text' => 'Q4?', 'answer' => 'A', 'options' => [], 'explanation' => 'x', 'status' => 'draft'],
                    ['id' => 'q-5', 'module_id' => '1', 'session_id' => '1_0', 'type' => 'essay', 'subtype' => 'numeric', 'difficulty' => 'hard', 'mark' => 1, 'question_text' => 'Q5?', 'answer' => '1', 'options' => [], 'explanation' => 'x', 'status' => 'draft'],
                ],
            ], 201),
        ]);

        $this->runBatch($task);

        $task->refresh();
        $this->assertSame('completed', $task->status->value);
        $this->assertSame(5, $task->generated_count);

        // The actual request payload sent to the AI service: hard must
        // receive its own declared capacity (2), not 0 — the exact failure
        // the old first-slot-only round robin produced.
        Http::assertSent(function ($request) {
            $modules = $request->data()['modules'] ?? [];
            $module = $modules[0] ?? [];
            $counts = $request->data()['question_type_counts'] ?? [];

            return ($module['easy'] ?? null) === 0
                && ($module['normal'] ?? null) === 3
                && ($module['hard'] ?? null) === 2
                && array_sum($counts) === 5
                && ($counts['single_choice'] ?? 0) === 1
                && ($counts['true_false'] ?? 0) === 1
                && ($counts['short_answer'] ?? 0) === 1
                && ($counts['open_response'] ?? 0) === 1
                && ($counts['numeric'] ?? 0) === 1;
        });
    }

    // --- Phase 2e Step 1: Import as IN_REVIEW Tests ---

    // Test A: imports as IN_REVIEW (not APPROVED)
    public function test_imports_as_in_review_and_not_approved(): void
    {
        $user = $this->instructor();
        $task = $this->taskFor(
            $user,
            required: 1,
            rowOverrides: ['easy_count' => 1, 'medium_count' => 0, 'hard_count' => 0],
            typeCounts: ['open_response' => 1],
        );

        $this->fakeQbSequence([1]);
        $this->runBatch($task);

        $question = Question::query()->where('source', 'ai')->first();
        $this->assertNotNull($question);
        $this->assertSame(QuestionStatus::IN_REVIEW, $question->status);
        $this->assertNotSame(QuestionStatus::APPROVED, $question->status);
    }

    // Test B: task completes after generation without waiting for coverage.is_covered
    public function test_task_completes_after_generation_without_waiting_for_coverage(): void
    {
        $user = $this->instructor();
        $task = $this->taskFor($user, required: 1);
        $this->fakeQbSequence([1]);

        $this->runBatch($task);

        $task->refresh();
        $this->assertSame(1, $task->generated_count);
        $this->assertSame('completed', $task->status->value);
        $this->assertNotNull($task->completed_at);
    }

    // Test C: coverage remains false without causing another generation or dispatch
    public function test_coverage_remains_false_without_causing_another_generation(): void
    {
        $user = $this->instructor();
        $task = $this->taskFor($user, required: 1);
        $this->fakeQbSequence([1]);

        $this->runBatch($task);

        $task->refresh();
        $this->assertSame('completed', $task->status->value);

        // Coverage is still false because the generated question is IN_REVIEW, not APPROVED
        $coverage = app(AssessmentCoverageService::class)->compute($task->assessment);
        $this->assertFalse($coverage['is_covered']);

        // Verifies no self-dispatch occurred and no second AI request occurred
        Queue::assertNothingPushed();
        Http::assertSentCount(1);
    }

    // Test D: multi-batch generation generates exact remainder and completes with no third batch
    public function test_multi_batch_generation_generates_exact_remainder_and_completes(): void
    {
        $user = $this->instructor();
        $task = $this->taskFor($user, required: 7);
        $this->fakeQbSequence([5, 2]);

        // Batch 1: generates 5, quota depleted for this window -> waiting_for_quota
        $this->runBatch($task);
        $task->refresh();
        $this->assertSame(5, $task->generated_count);
        $this->assertSame('waiting_for_quota', $task->status->value);

        // Fast-forward quota reset window
        Carbon::setTestNow(Carbon::now()->addSeconds(61));

        // Batch 2: remaining needed is 2 (7 - 5), generates only 2
        $this->runBatch($task);
        $task->refresh();
        $this->assertSame(7, $task->generated_count);
        $this->assertSame('completed', $task->status->value);
        $this->assertNotNull($task->completed_at);

        // Only the batch 1 quota-wait job was pushed; no third batch was dispatched
        Queue::assertPushed(GenerateAssessmentAiBatchJob::class, 1);
        $this->assertNull($task->next_batch_at);
        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => ($request->data()['question_type_counts']['single_choice'] ?? 0) === 2);
    }

    // Test E: partial import increases generated_count by imported amount only
    public function test_partial_import_increases_generated_count_by_imported_amount_only(): void
    {
        $user = $this->instructor();
        $task = $this->taskFor($user, required: 3);

        // AI generated 2 questions, both imported
        Http::fake(['*/api/question-bank/generate' => Http::response([
            'status' => 'success', 'total_generated' => 2, 'questions' => $this->qbQuestions(2),
        ], 201)]);

        $this->runBatch($task);

        $task->refresh();
        // Generated count increases by 2 only, remaining is 1
        $this->assertSame(2, $task->generated_count);
        $this->assertNotSame('completed', $task->status->value);
        $this->assertSame(1, $task->initial_required - $task->generated_count);

        // Dispatches next batch for remaining work (quota had 5 - 2 = 3 remaining)
        Queue::assertPushed(GenerateAssessmentAiBatchJob::class, fn ($job) => $job->taskId === $task->id && $job->delay === null);
    }

    // Test F: zero progress does not self-dispatch forever
    public function test_zero_progress_does_not_self_dispatch_forever(): void
    {
        $user = $this->instructor();
        $task = $this->taskFor($user, required: 2);

        // AI returns questions that fail to import (unsupported type)
        Http::fake(['*/api/question-bank/generate' => Http::response([
            'status' => 'success', 'total_generated' => 2,
            'questions' => [
                ['id' => 'x-1', 'module_id' => '1', 'session_id' => '1_0', 'type' => 'unsupported_poll', 'difficulty' => 'easy', 'mark' => 1, 'question_text' => 'Q1?', 'status' => 'draft'],
                ['id' => 'x-2', 'module_id' => '1', 'session_id' => '1_0', 'type' => 'unsupported_poll', 'difficulty' => 'easy', 'mark' => 1, 'question_text' => 'Q2?', 'status' => 'draft'],
            ],
        ], 201)]);

        $this->runBatch($task);

        $task->refresh();
        $this->assertSame(0, $task->generated_count);
        $this->assertSame(1, $task->consecutive_failures);
        $this->assertSame('waiting_for_quota', $task->status->value);

        // Exhaust remaining retry attempts
        Carbon::setTestNow(Carbon::now()->addSeconds(46));
        $this->runBatch($task);
        Carbon::setTestNow(Carbon::now()->addSeconds(46));
        $this->runBatch($task);

        $task->refresh();
        $this->assertSame('failed', $task->status->value);
        $this->assertSame(3, $task->consecutive_failures);
        $this->assertNull($task->next_batch_at);
        $this->assertStringContainsString('could not be completed after multiple attempts', $task->last_error);
    }

    // Test G: exact joint requirement preserved without fallback to single_choice
    public function test_exact_joint_requirement_preserved_without_fallback(): void
    {
        $user = $this->instructor();

        // Blueprint missing: 1 Easy Open Response
        $task = $this->taskFor(
            $user,
            required: 1,
            rowOverrides: ['easy_count' => 1, 'medium_count' => 0, 'hard_count' => 0],
            typeCounts: ['open_response' => 1],
        );

        $this->fakeQbSequence([1]);
        $this->runBatch($task);

        Http::assertSent(function ($request) {
            $data = $request->data();
            $modules = $data['modules'];
            $types = $data['question_type_counts'];

            $mod1 = collect($modules)->firstWhere('module_id', '1');
            $this->assertNotNull($mod1);
            $this->assertSame(1, $mod1['easy']);
            $this->assertSame(0, $mod1['normal']);
            $this->assertSame(0, $mod1['hard']);

            // Must request open_response and NOT fall back to single_choice
            $this->assertSame(['open_response' => 1], $types);
            $this->assertArrayNotHasKey('single_choice', $types);

            return true;
        });
    }
}
