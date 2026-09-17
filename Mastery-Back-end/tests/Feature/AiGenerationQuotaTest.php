<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Exceptions\AiGenerationQuotaExceededException;
use App\Models\AcademicNode;
use App\Models\AcademicScopeAssignment;
use App\Models\Topic;
use App\Models\User;
use App\Services\AI\AiGenerationQuotaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The 5-generated-questions-per-60-second quota on Question Bank -> "Generate
 * with AI" direct generation (DirectQuestionGenerationController + the
 * AiGenerationQuotaService it delegates to). Deliberately its own file,
 * separate from DirectQuestionGenerationApiTest, since it exercises an
 * orthogonal concern (rate limiting) against the same endpoint — reuses that
 * file's exact fixture shape (diploma/topic/modules/sessions_chatbot) so a
 * generation request is valid enough to reach the quota check.
 */
class AiGenerationQuotaTest extends TestCase
{
    use RefreshDatabase;

    private AcademicNode $diploma;

    private Topic $topic;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-09-15 09:00:00');
        config(['question_bank.enabled' => true, 'question_bank.base_url' => 'http://qb.test:8002']);

        $this->diploma = AcademicNode::query()->create(['level' => 'diploma', 'title' => 'AI', 'status' => 'active']);
        $this->topic = Topic::query()->create([
            'name' => 'Generative AI Overview',
            'diploma_node_id' => $this->diploma->id,
            'kind' => 'topic', 'status' => 'active', 'display_order' => 1,
        ]);
        DB::table('modules')->insert(
            ['diploma_id' => 'ai', 'module_id' => 1, 'module_name' => 'Generative AI Overview', 'updated_at' => now()],
        );
        DB::table('sessions_chatbot')->insert(
            ['diploma_id' => 'ai', 'module_id' => 1, 'session_id' => '1_0', 'session_name' => 'A', 'updated_at' => now()],
        );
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
        AcademicScopeAssignment::query()->create([
            'user_id' => $user->id,
            'diploma_node_id' => $this->diploma->id,
            'group_id' => null,
        ]);

        return $user;
    }

    private function types(array $overrides = []): array
    {
        return array_merge([
            'single_choice' => 0, 'multiple_response' => 0, 'true_false' => 0,
            'short_answer' => 0, 'numeric' => 0, 'open_response' => 0, 'code' => 0,
        ], $overrides);
    }

    /** A single-topic, single-type request for exactly $count questions — the minimal valid shape. */
    private function bodyForCount(int $count): array
    {
        return [
            'academic_context' => ['topics' => [[
                'topic_id' => $this->topic->id,
                'session_ids' => ['1_0'],
                'difficulty' => ['easy' => $count, 'medium' => 0, 'hard' => 0],
            ]]],
            'total_questions' => $count,
            'types' => $this->types(['single_choice' => $count]),
        ];
    }

    private function generate(int $count)
    {
        return $this->postJson('/api/questions/generate', $this->bodyForCount($count));
    }

    private function quotaStatus()
    {
        return $this->getJson('/api/questions/ai-generation-quota');
    }

    private function fakeQb(int $count): void
    {
        Http::fake(['*/api/question-bank/generate' => Http::response([
            'status' => 'success', 'total_generated' => $count, 'questions' => $this->qbQuestions($count),
        ], 201)]);
    }

    private function qbQuestions(int $count): array
    {
        return array_map(
            fn ($i) => [
                'id' => 'q-'.uniqid('', true).'-'.$i,
                'module_id' => '1', 'session_id' => '1_0',
                'type' => 'mcq', 'difficulty' => 'easy', 'mark' => 1,
                'question_text' => "Q{$i}?", 'answer' => 'Alpha', 'options' => ['Alpha', 'Beta'],
                'explanation' => 'x', 'status' => 'draft',
            ],
            range(1, $count),
        );
    }

    /**
     * Http::fake() re-registered with the SAME url pattern does not override
     * an earlier registration — Laravel checks stubs in registration order
     * and the first match wins — so a test that calls generate() more than
     * once with a different fake response each time must use a real
     * sequence, exactly like DirectQuestionGenerationApiTest's own
     * already-imported/approved regression tests do.
     */
    private function fakeQbSequence(array $counts): void
    {
        $sequence = Http::fakeSequence('*/api/question-bank/generate');
        foreach ($counts as $count) {
            $sequence->push(['status' => 'success', 'total_generated' => $count, 'questions' => $this->qbQuestions($count)], 201);
        }
    }

    // 1. fresh user has 0 / 5 used
    public function test_fresh_user_has_zero_of_five_used(): void
    {
        Sanctum::actingAs($this->instructor(), ['*']);

        $this->quotaStatus()->assertOk()
            ->assertJsonPath('data.limit', 5)
            ->assertJsonPath('data.used', 0)
            ->assertJsonPath('data.remaining', 5)
            ->assertJsonPath('data.reset_in_seconds', 0);
    }

    // 2. generating 2 -> 2 / 5
    public function test_generating_two_uses_two_of_five(): void
    {
        Sanctum::actingAs($this->instructor(), ['*']);
        $this->fakeQb(2);

        $this->generate(2)->assertStatus(201)
            ->assertJsonPath('data.quota.used', 2)
            ->assertJsonPath('data.quota.remaining', 3);

        $this->quotaStatus()->assertJsonPath('data.used', 2)->assertJsonPath('data.remaining', 3);
    }

    // 3. same user can generate 3 more -> 5 / 5
    public function test_same_user_can_generate_three_more_reaching_five(): void
    {
        Sanctum::actingAs($this->instructor(), ['*']);
        $this->fakeQbSequence([2, 3]);
        $this->generate(2)->assertStatus(201);

        $this->generate(3)->assertStatus(201)
            ->assertJsonPath('data.quota.used', 5)
            ->assertJsonPath('data.quota.remaining', 0);
    }

    // 4. sixth question during same window rejected
    public function test_sixth_question_in_same_window_is_rejected(): void
    {
        Sanctum::actingAs($this->instructor(), ['*']);
        $this->fakeQb(5);
        $this->generate(5)->assertStatus(201);

        Http::fake(); // nothing should be sent for the rejected attempt
        $this->generate(1)->assertStatus(429)
            ->assertJsonPath('errors.reason', 'ai_generation_quota_exceeded')
            ->assertJsonPath('errors.quota.remaining', 0);
        Http::assertNothingSent();
    }

    // 5. single request > 5 rejected
    public function test_single_request_over_five_is_rejected(): void
    {
        Sanctum::actingAs($this->instructor(), ['*']);

        $this->generate(6)->assertStatus(429)
            ->assertJsonPath('errors.reason', 'ai_generation_quota_exceeded')
            ->assertJsonPath('errors.quota.remaining', 5);
        Http::assertNothingSent();
        $this->quotaStatus()->assertJsonPath('data.used', 0);
    }

    // 6. request greater than remaining rejected
    public function test_request_greater_than_remaining_is_rejected(): void
    {
        Sanctum::actingAs($this->instructor(), ['*']);
        $this->fakeQb(3);
        $this->generate(3)->assertStatus(201);

        Http::fake();
        $response = $this->generate(3)->assertStatus(429)
            ->assertJsonPath('errors.reason', 'ai_generation_quota_exceeded')
            ->assertJsonPath('errors.quota.remaining', 2);
        $this->assertStringContainsString('2 more AI question', $response->json('message'));
        Http::assertNothingSent();
    }

    // 7. different user has independent quota
    public function test_different_users_have_independent_quota(): void
    {
        $userA = $this->instructor();
        $userB = $this->instructor();
        $this->fakeQbSequence([5, 5]);

        Sanctum::actingAs($userA, ['*']);
        $this->generate(5)->assertStatus(201)->assertJsonPath('data.quota.remaining', 0);

        Sanctum::actingAs($userB, ['*']);
        $this->generate(5)->assertStatus(201)->assertJsonPath('data.quota.remaining', 0);
    }

    // 8. quota resets after 60 seconds
    public function test_quota_resets_after_sixty_seconds(): void
    {
        Sanctum::actingAs($this->instructor(), ['*']);
        $this->fakeQbSequence([5, 1]);
        $this->generate(5)->assertStatus(201)->assertJsonPath('data.quota.remaining', 0);

        Carbon::setTestNow(Carbon::now()->addSeconds(61));

        $this->quotaStatus()->assertJsonPath('data.used', 0)->assertJsonPath('data.remaining', 5);

        $this->generate(1)->assertStatus(201)->assertJsonPath('data.quota.used', 1);
    }

    // 9. failed AI generation does NOT consume quota
    public function test_failed_ai_generation_does_not_consume_quota(): void
    {
        Sanctum::actingAs($this->instructor(), ['*']);
        Http::fake(['*/api/question-bank/generate' => Http::response(['detail' => 'boom'], 500)]);

        $this->generate(3)->assertStatus(502);

        $this->quotaStatus()->assertJsonPath('data.used', 0)->assertJsonPath('data.remaining', 5);
    }

    // 10. validation failure does NOT consume quota
    public function test_validation_failure_does_not_consume_quota(): void
    {
        Sanctum::actingAs($this->instructor(), ['*']);

        $this->postJson('/api/questions/generate', [
            'academic_context' => ['topics' => []],
            'total_questions' => 3,
            'types' => $this->types(['single_choice' => 3]),
        ])->assertStatus(422);
        Http::assertNothingSent();

        $this->quotaStatus()->assertJsonPath('data.used', 0)->assertJsonPath('data.remaining', 5);
    }

    // 11. exhausted response contains reset seconds
    public function test_exhausted_response_contains_reset_seconds(): void
    {
        Sanctum::actingAs($this->instructor(), ['*']);
        $this->fakeQb(5);
        $this->generate(5)->assertStatus(201);

        Carbon::setTestNow(Carbon::now()->addSeconds(20));
        Http::fake();
        $response = $this->generate(1)->assertStatus(429);
        $resetIn = $response->json('errors.quota.reset_in_seconds');
        $this->assertIsInt($resetIn);
        $this->assertGreaterThan(0, $resetIn);
        $this->assertLessThanOrEqual(40, $resetIn);
    }

    // 12. successful response contains quota metadata
    public function test_successful_response_contains_quota_metadata(): void
    {
        Sanctum::actingAs($this->instructor(), ['*']);
        $this->fakeQb(2);

        $this->generate(2)->assertStatus(201)->assertJsonStructure([
            'data' => ['quota' => ['limit', 'used', 'remaining', 'reset_in_seconds']],
        ]);
    }

    // 13. refresh/status endpoint reports current quota
    public function test_quota_status_endpoint_reports_current_quota(): void
    {
        Sanctum::actingAs($this->instructor(), ['*']);
        $this->fakeQb(2);
        $this->generate(2)->assertStatus(201);

        $this->quotaStatus()->assertOk()
            ->assertJsonPath('data.limit', 5)
            ->assertJsonPath('data.used', 2)
            ->assertJsonPath('data.remaining', 3);
    }

    // 14. simultaneous/boundary behavior cannot exceed 5 — PHPUnit is single
    // threaded, so true concurrency cannot be reproduced; this exercises the
    // same atomic reserve() a race would hit: a second batch arriving while
    // the first's reservation is still standing must never be allowed to
    // push `used` past the limit, exactly like two threads racing would need.
    public function test_reservations_can_never_together_exceed_the_limit(): void
    {
        $quota = app(AiGenerationQuotaService::class);
        $userId = 999001;

        $first = $quota->reserve($userId, 4);
        $this->assertSame(4, $first['used']);

        $this->expectException(AiGenerationQuotaExceededException::class);
        $quota->reserve($userId, 4);
    }

    // Only the actually-generated count is consumed, not the requested one —
    // the AI service returning fewer items than requested must release the
    // shortfall back to the quota.
    public function test_shortfall_between_requested_and_generated_is_released(): void
    {
        Sanctum::actingAs($this->instructor(), ['*']);
        Http::fake(['*/api/question-bank/generate' => Http::response([
            'status' => 'success', 'total_generated' => 2,
            'questions' => [
                ['id' => 'short-1', 'module_id' => '1', 'session_id' => '1_0', 'type' => 'mcq', 'difficulty' => 'easy', 'mark' => 1, 'question_text' => 'Q1?', 'answer' => 'A', 'options' => ['A', 'B'], 'status' => 'draft'],
                ['id' => 'short-2', 'module_id' => '1', 'session_id' => '1_0', 'type' => 'mcq', 'difficulty' => 'easy', 'mark' => 1, 'question_text' => 'Q2?', 'answer' => 'A', 'options' => ['A', 'B'], 'status' => 'draft'],
            ],
        ], 201)]);

        // Requested 5, AI only actually generated 2.
        $this->generate(5)->assertStatus(201)->assertJsonPath('data.quota.used', 2)->assertJsonPath('data.quota.remaining', 3);
    }

    // Cooldown starts from the moment generation completes (not from request start)
    public function test_cooldown_starts_from_generation_completion(): void
    {
        Sanctum::actingAs($this->instructor(), ['*']);

        // Simulate that AI generation took 40 seconds
        Http::fake(['*/api/question-bank/generate' => function () {
            Carbon::setTestNow(Carbon::now()->addSeconds(40));

            return Http::response([
                'status' => 'success', 'total_generated' => 5, 'questions' => $this->qbQuestions(5),
            ], 201);
        }]);

        $response = $this->generate(5)->assertStatus(201);
        // The reset_in_seconds must be a fresh 60 seconds starting from completion, NOT 20 seconds!
        $response->assertJsonPath('data.quota.reset_in_seconds', 60);

        // Advance 59 seconds: quota is still active
        Carbon::setTestNow(Carbon::now()->addSeconds(59));
        $this->quotaStatus()->assertJsonPath('data.remaining', 0)->assertJsonPath('data.reset_in_seconds', 1);

        // Advance 1 more second: full 60 seconds passed from completion, now reset!
        Carbon::setTestNow(Carbon::now()->addSeconds(1));
        $this->quotaStatus()->assertJsonPath('data.remaining', 5)->assertJsonPath('data.reset_in_seconds', 0);
    }

    // If 0 questions are generated, the quota is released completely so the button is never locked
    public function test_zero_questions_generated_releases_quota_completely(): void
    {
        Sanctum::actingAs($this->instructor(), ['*']);
        Http::fake(['*/api/question-bank/generate' => Http::response([
            'status' => 'success', 'total_generated' => 0, 'questions' => [],
        ], 201)]);

        $this->generate(5)->assertStatus(422);

        $this->quotaStatus()->assertOk()
            ->assertJsonPath('data.used', 0)
            ->assertJsonPath('data.remaining', 5)
            ->assertJsonPath('data.reset_in_seconds', 0);
    }
}

