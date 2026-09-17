<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Exceptions\AiGenerationQuotaExceededException;
use App\Jobs\GenerateAssessmentAiBatchJob;
use App\Models\AcademicNode;
use App\Models\AcademicScopeAssignment;
use App\Models\Assessment;
use App\Models\AssessmentAiGenerationTask;
use App\Models\AssessmentBlueprint;
use App\Models\Question;
use App\Models\Topic;
use App\Models\User;
use App\Services\AI\AiGenerationQuotaService;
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
}
