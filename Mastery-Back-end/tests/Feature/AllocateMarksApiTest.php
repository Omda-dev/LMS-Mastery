<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Integration-audit Step 6: POST /api/questions/allocate-marks proxies the
 * AI Question Bank's own POST /api/question-bank/allocate-marks
 * (AI/QB app/api/question_bank.py's allocate_marks_endpoint(), backed by
 * allocate_integer_marks() — confirmed via
 * AI/QB tests/test_allocate_marks_api.py). Laravel never reimplements that
 * algorithm; these tests assert request translation (medium -> normal),
 * response normalization (normal -> medium), validation, and failure
 * handling only, all against a mocked AI response.
 */
class AllocateMarksApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['question_bank.enabled' => true, 'question_bank.base_url' => 'http://qb.test:8002']);
    }

    private function instructor(): User
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::INSTRUCTOR->value);

        return $user;
    }

    private function body(array $overrides = []): array
    {
        return array_merge([
            'total_marks' => 40,
            'difficulty_counts' => ['easy' => 3, 'medium' => 5, 'hard' => 2],
        ], $overrides);
    }

    private function fakeAllocate(array $response, int $status = 200): void
    {
        Http::fake(['*/api/question-bank/allocate-marks' => Http::response($response, $status)]);
    }

    private function aiAllocationResponse(): array
    {
        return [
            'total_marks' => 40,
            'total_questions' => 10,
            'difficulty_counts' => ['easy' => 3, 'normal' => 5, 'hard' => 2],
            'allocations' => [
                ['difficulty' => 'easy', 'mark' => 1], ['difficulty' => 'easy', 'mark' => 1], ['difficulty' => 'easy', 'mark' => 1],
                ['difficulty' => 'normal', 'mark' => 5], ['difficulty' => 'normal', 'mark' => 5], ['difficulty' => 'normal', 'mark' => 5],
                ['difficulty' => 'normal', 'mark' => 4], ['difficulty' => 'normal', 'mark' => 4],
                ['difficulty' => 'hard', 'mark' => 7], ['difficulty' => 'hard', 'mark' => 7],
            ],
            'summary' => [
                'easy' => ['count' => 3, 'total_marks' => 3, 'marks_per_question' => [1, 1, 1]],
                'normal' => ['count' => 5, 'total_marks' => 23, 'marks_per_question' => [5, 5, 5, 4, 4]],
                'hard' => ['count' => 2, 'total_marks' => 14, 'marks_per_question' => [7, 7]],
            ],
        ];
    }

    // ---- authorization -------------------------------------------------

    public function test_an_instructor_can_allocate_marks(): void
    {
        Sanctum::actingAs($this->instructor(), ['*']);
        $this->fakeAllocate($this->aiAllocationResponse());

        $this->postJson('/api/questions/allocate-marks', $this->body())->assertOk();
    }

    public function test_a_student_cannot_allocate_marks(): void
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::STUDENT->value);
        Sanctum::actingAs($user, ['*']);

        $this->postJson('/api/questions/allocate-marks', $this->body())->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_a_content_reviewer_cannot_allocate_marks(): void
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::CONTENT_REVIEWER->value);
        Sanctum::actingAs($user, ['*']);

        $this->postJson('/api/questions/allocate-marks', $this->body())->assertForbidden();
        Http::assertNothingSent();
    }

    // ---- validation ------------------------------------------------------

    public function test_total_marks_must_be_a_positive_integer(): void
    {
        Sanctum::actingAs($this->instructor(), ['*']);

        $this->postJson('/api/questions/allocate-marks', $this->body(['total_marks' => 0]))
            ->assertStatus(422)->assertJsonValidationErrors('total_marks');
        $this->postJson('/api/questions/allocate-marks', $this->body(['total_marks' => -5]))
            ->assertStatus(422)->assertJsonValidationErrors('total_marks');
        Http::assertNothingSent();
    }

    public function test_difficulty_counts_summing_to_zero_is_rejected(): void
    {
        Sanctum::actingAs($this->instructor(), ['*']);

        $this->postJson('/api/questions/allocate-marks', $this->body(['difficulty_counts' => ['easy' => 0, 'medium' => 0, 'hard' => 0]]))
            ->assertStatus(422)->assertJsonValidationErrors('difficulty_counts');
        Http::assertNothingSent();
    }

    public function test_total_marks_below_question_count_is_rejected(): void
    {
        Sanctum::actingAs($this->instructor(), ['*']);

        // 10 questions requested, only 5 marks available.
        $this->postJson('/api/questions/allocate-marks', $this->body(['total_marks' => 5]))
            ->assertStatus(422)->assertJsonValidationErrors('total_marks');
        Http::assertNothingSent();
    }

    // ---- request / response mapping --------------------------------------

    public function test_medium_is_translated_to_normal_in_the_ai_request(): void
    {
        Sanctum::actingAs($this->instructor(), ['*']);
        $this->fakeAllocate($this->aiAllocationResponse());

        $this->postJson('/api/questions/allocate-marks', $this->body())->assertOk();

        Http::assertSent(function ($request) {
            $body = $request->data();

            return $request->url() === 'http://qb.test:8002/api/question-bank/allocate-marks'
                && $request->method() === 'POST'
                && $body['total_marks'] === 40
                && $body['difficulty_counts'] === ['easy' => 3, 'normal' => 5, 'hard' => 2]
                && ! array_key_exists('medium', $body['difficulty_counts']);
        });
    }

    public function test_normal_is_translated_back_to_medium_in_the_response(): void
    {
        Sanctum::actingAs($this->instructor(), ['*']);
        $this->fakeAllocate($this->aiAllocationResponse());

        $response = $this->postJson('/api/questions/allocate-marks', $this->body())->assertOk();

        $response->assertJsonPath('data.total_marks', 40)
            ->assertJsonPath('data.total_questions', 10)
            ->assertJsonPath('data.difficulty_counts', ['easy' => 3, 'medium' => 5, 'hard' => 2])
            ->assertJsonPath('data.summary.medium.count', 5)
            ->assertJsonMissingPath('data.difficulty_counts.normal')
            ->assertJsonMissingPath('data.summary.normal');

        $allocations = $response->json('data.allocations');
        $this->assertCount(10, $allocations);
        $this->assertSame(['easy', 'medium', 'hard'], array_values(array_unique(array_column($allocations, 'difficulty'))));
        $this->assertSame(40, array_sum(array_column($allocations, 'mark')));
    }

    // ---- failure handling --------------------------------------------------

    public function test_service_disabled_is_handled(): void
    {
        config(['question_bank.enabled' => false]);
        Sanctum::actingAs($this->instructor(), ['*']);

        $this->postJson('/api/questions/allocate-marks', $this->body())
            ->assertStatus(503)->assertJsonPath('errors.reason', 'disabled');
        Http::assertNothingSent();
    }

    public function test_connection_failure_is_handled_without_retry(): void
    {
        Sanctum::actingAs($this->instructor(), ['*']);
        $calls = 0;
        Http::fake(function () use (&$calls) {
            $calls++;
            throw new ConnectionException('cURL error 7: Failed to connect');
        });

        $this->postJson('/api/questions/allocate-marks', $this->body())
            ->assertStatus(503)->assertJsonPath('errors.reason', 'unreachable');
        $this->assertSame(1, $calls);
    }

    public function test_timeout_is_handled(): void
    {
        Sanctum::actingAs($this->instructor(), ['*']);
        Http::fake(fn () => throw new ConnectionException('cURL error 28: Operation timed out'));

        $this->postJson('/api/questions/allocate-marks', $this->body())
            ->assertStatus(504)->assertJsonPath('errors.reason', 'timeout');
    }

    public function test_ai_rejection_surfaces_its_detail_message(): void
    {
        Sanctum::actingAs($this->instructor(), ['*']);
        $this->fakeAllocate(['detail' => 'Total marks (5) cannot be less than total number of questions (10).'], 400);

        $this->postJson('/api/questions/allocate-marks', $this->body())
            ->assertStatus(422)
            ->assertJsonPath('errors.reason', 'invalid_request')
            ->assertJsonPath('message', 'Total marks (5) cannot be less than total number of questions (10).');
    }

    public function test_unreadable_ai_response_is_handled(): void
    {
        Sanctum::actingAs($this->instructor(), ['*']);
        $this->fakeAllocate(['status' => 'success'], 200); // no `allocations` key

        $this->postJson('/api/questions/allocate-marks', $this->body())
            ->assertStatus(502)->assertJsonPath('errors.reason', 'invalid_payload');
    }

    public function test_upstream_server_error_does_not_leak_the_raw_body(): void
    {
        Sanctum::actingAs($this->instructor(), ['*']);
        $this->fakeAllocate(['detail' => 'Traceback ... RuntimeError: boom'], 500);

        $response = $this->postJson('/api/questions/allocate-marks', $this->body())
            ->assertStatus(502)->assertJsonPath('errors.reason', 'bad_response');
        $this->assertStringNotContainsStringIgnoringCase('traceback', $response->getContent());
    }
}
