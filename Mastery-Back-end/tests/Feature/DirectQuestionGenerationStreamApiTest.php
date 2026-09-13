<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Models\AcademicNode;
use App\Models\AcademicScopeAssignment;
use App\Models\Question;
use App\Models\Topic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Integration-audit Step 7: POST /api/questions/generate-stream proxies the
 * AI Question Bank's own POST /api/question-bank/generate-stream
 * (AI/QB app/api/question_bank.py's generate_questions_stream(), confirmed
 * via every progress_callback() call site in AI/QB
 * app/workflows/question_generator.py — each frame is plain
 * `data: <json>\n\n` with no `event:`/`id:` line). These tests fake the raw
 * SSE bytes an upstream response would contain; no live AI service is used.
 */
class DirectQuestionGenerationStreamApiTest extends TestCase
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
            'name' => 'Generative AI Overview',
            'diploma_node_id' => $this->diploma->id,
            'kind' => 'topic', 'status' => 'active', 'display_order' => 1,
        ]);
        DB::table('modules')->insert(['diploma_id' => 'ai', 'module_id' => 1, 'module_name' => 'Generative AI Overview', 'updated_at' => now()]);
        DB::table('sessions_chatbot')->insert(['diploma_id' => 'ai', 'module_id' => 1, 'session_id' => '1_0', 'session_name' => 'A', 'updated_at' => now()]);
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

    private function body(array $overrides = []): array
    {
        return array_merge([
            'academic_context' => ['topics' => [[
                'topic_id' => $this->topic->id,
                'session_ids' => ['1_0'],
                'difficulty' => ['easy' => 1, 'medium' => 0, 'hard' => 0],
            ]]],
            'total_questions' => 1,
            'types' => [
                'single_choice' => 1, 'multiple_response' => 0, 'true_false' => 0,
                'short_answer' => 0, 'numeric' => 0, 'open_response' => 0, 'code' => 0,
            ],
        ], $overrides);
    }

    /** @param list<array<string, mixed>> $events */
    private function sseBodyFrom(array $events): string
    {
        $body = '';
        foreach ($events as $event) {
            $body .= 'data: '.json_encode($event)."\n\n";
        }

        return $body;
    }

    private function fakeStream(string $rawBody, int $status = 200): void
    {
        Http::fake([
            '*/api/question-bank/generate-stream' => Http::response($rawBody, $status, ['Content-Type' => 'text/event-stream']),
        ]);
    }

    private function qbQuestion(array $overrides = []): array
    {
        return array_merge([
            'id' => 'qb-'.uniqid(),
            'module_id' => '1', 'session_id' => '1_0',
            'type' => 'mcq', 'difficulty' => 'easy', 'mark' => 2,
            'question_text' => 'Q?', 'answer' => 'Alpha', 'options' => ['Alpha', 'Beta', 'Gamma'],
            'explanation' => 'x', 'status' => 'draft',
        ], $overrides);
    }

    private function events(string $streamedContent): array
    {
        $events = [];
        foreach (explode("\n\n", $streamedContent) as $frame) {
            $frame = trim($frame);
            if (! str_starts_with($frame, 'data:')) {
                continue;
            }
            $events[] = json_decode(trim(substr($frame, 5)), true);
        }

        return $events;
    }

    // ---- pre-stream failures return normal JSON, not SSE ------------------

    public function test_unauthorized_role_gets_a_normal_403_not_sse(): void
    {
        $reviewer = User::factory()->create();
        $reviewer->assignRole(RoleEnum::CONTENT_REVIEWER->value);
        Sanctum::actingAs($reviewer, ['*']);

        $response = $this->postJson('/api/questions/generate-stream', $this->body());
        $response->assertForbidden();
        $this->assertStringNotContainsString('text/event-stream', (string) $response->headers->get('Content-Type'));
        Http::assertNothingSent();
    }

    public function test_invalid_topic_gets_a_normal_422_not_sse(): void
    {
        Sanctum::actingAs($this->instructor(), ['*']);

        $response = $this->postJson('/api/questions/generate-stream', $this->body([
            'academic_context' => ['topics' => [[
                'topic_id' => '11111111-1111-1111-1111-111111111111',
                'session_ids' => [], 'difficulty' => ['easy' => 1, 'medium' => 0, 'hard' => 0],
            ]]],
        ]));
        $response->assertStatus(422);
        $this->assertStringNotContainsString('text/event-stream', (string) $response->headers->get('Content-Type'));
        Http::assertNothingSent();
    }

    public function test_unscoped_instructor_gets_a_normal_403_not_sse(): void
    {
        Sanctum::actingAs($this->instructor(scoped: false), ['*']);

        $response = $this->postJson('/api/questions/generate-stream', $this->body());
        $response->assertStatus(403)->assertJsonPath('errors.reason', 'unauthorized_diploma');
        Http::assertNothingSent();
    }

    // ---- successful stream --------------------------------------------------

    public function test_progress_events_are_forwarded_and_completed_event_is_rebuilt_from_the_importer(): void
    {
        $instructor = $this->instructor();
        Sanctum::actingAs($instructor, ['*']);

        $this->fakeStream($this->sseBodyFrom([
            ['status' => 'init', 'progress' => 5, 'message' => 'Input validation passed.'],
            ['status' => 'planning', 'progress' => 15, 'message' => 'Distribution planned.'],
            [
                'status' => 'completed', 'progress' => 100, 'message' => 'done',
                'questions' => [$this->qbQuestion(['id' => 'stream-q-1'])],
            ],
        ]));

        $response = $this->postJson('/api/questions/generate-stream', $this->body());
        $response->assertOk();
        $this->assertStringContainsString('text/event-stream', (string) $response->headers->get('Content-Type'));

        $events = $this->events($response->streamedContent());
        $statuses = array_column($events, 'status');
        $this->assertSame(['init', 'planning', 'completed'], $statuses);

        // Progress events pass through unchanged.
        $this->assertSame(5, $events[0]['progress']);
        $this->assertSame(15, $events[1]['progress']);

        // The completed event is Laravel's own importer-shaped payload, not
        // the AI's raw wire format — same keys the synchronous endpoint uses.
        $completed = $events[2];
        $this->assertSame(1, $completed['total_imported']);
        $this->assertArrayHasKey('questions', $completed);
        $this->assertSame('single_choice', $completed['questions'][0]['type']);

        $this->assertSame(1, Question::query()->where('ai_question_id', 'stream-q-1')->count());
        $imported = Question::query()->where('ai_question_id', 'stream-q-1')->firstOrFail();
        $this->assertSame('ai', $imported->source->value);
        // Generation-acceptance workflow: streaming direct generation uses
        // the same draft-first semantics as non-streaming direct generation
        // (see DirectQuestionGenerationController's class docblock).
        $this->assertSame('draft', $imported->status->value);
    }

    /**
     * Bug fix regression — the exact real-world browser scenario reported:
     * Topic "Module 1 Generative AI Overview", Easy=1, Total Questions=1,
     * type distribution = Multiple Response only. The faked completed event
     * uses AI/QB's REAL response shape for subtype=multiple_response — a
     * native JSON array `answer` (confirmed by reading AI/QB
     * app/api/question_bank.py's _format_generated_questions() directly),
     * never the "; "-joined string every other test in this file uses.
     * Before the QuestionBankQuestionMapper fix, this exact request produced
     * an uncaught PHP "Array to string conversion" error, surfaced to the
     * browser as {"status":"error","reason":"unexpected_error","message":
     * "Question Bank generation failed unexpectedly."} — this test proves
     * the question is now genuinely imported instead.
     */
    public function test_a_multiple_response_item_with_a_real_ai_shaped_array_answer_is_genuinely_imported_via_streaming(): void
    {
        Sanctum::actingAs($this->instructor(), ['*']);

        $this->fakeStream($this->sseBodyFrom([
            ['status' => 'init', 'progress' => 5, 'message' => 'Input validation passed.'],
            [
                'status' => 'completed', 'progress' => 100, 'message' => 'done',
                'questions' => [$this->qbQuestion([
                    'id' => 'mr-real-shape-1',
                    'type' => 'mcq',
                    'subtype' => 'multiple_response',
                    'answer' => ['Alpha', 'Beta'],
                    'options' => ['Alpha', 'Beta', 'Gamma'],
                ])],
            ],
        ]));

        $response = $this->postJson('/api/questions/generate-stream', $this->body([
            'academic_context' => ['topics' => [[
                'topic_id' => $this->topic->id,
                'session_ids' => ['1_0'],
                'difficulty' => ['easy' => 1, 'medium' => 0, 'hard' => 0],
            ]]],
            'total_questions' => 1,
            'types' => [
                'single_choice' => 0, 'multiple_response' => 1, 'true_false' => 0,
                'short_answer' => 0, 'numeric' => 0, 'open_response' => 0, 'code' => 0,
            ],
        ]))->assertOk();

        $events = $this->events($response->streamedContent());
        $completed = end($events);

        // Never the generic failure — a genuine, successful import.
        $this->assertSame('completed', $completed['status'], 'Multiple Response must import successfully, not fail with a generic error.');
        $this->assertSame(1, $completed['total_imported']);
        $this->assertSame('multiple_response', $completed['questions'][0]['type']);

        $imported = Question::query()->where('ai_question_id', 'mr-real-shape-1')->firstOrFail();
        $this->assertSame('multiple_response', $imported->type->value);
        $this->assertSame(['correct' => ['Alpha', 'Beta']], $imported->correct_answer);
        $this->assertSame('ai', $imported->source->value);
        $this->assertSame('draft', $imported->status->value);
    }

    /**
     * Regression guard (requirement C): a working single_choice item in the
     * SAME batch as a real-shaped multiple_response item — both must import
     * successfully, proving the fix does not disturb the already-working type.
     */
    public function test_single_choice_and_multiple_response_both_import_successfully_in_the_same_batch(): void
    {
        Sanctum::actingAs($this->instructor(), ['*']);

        $this->fakeStream($this->sseBodyFrom([
            [
                'status' => 'completed', 'progress' => 100, 'message' => 'done',
                'questions' => [
                    $this->qbQuestion(['id' => 'sc-1', 'type' => 'mcq', 'answer' => 'Alpha', 'options' => ['Alpha', 'Beta', 'Gamma']]),
                    $this->qbQuestion(['id' => 'mr-1', 'type' => 'mcq', 'subtype' => 'multiple_response', 'answer' => ['Alpha', 'Beta'], 'options' => ['Alpha', 'Beta', 'Gamma']]),
                ],
            ],
        ]));

        $response = $this->postJson('/api/questions/generate-stream', $this->body([
            'academic_context' => ['topics' => [[
                'topic_id' => $this->topic->id,
                'session_ids' => ['1_0'],
                'difficulty' => ['easy' => 2, 'medium' => 0, 'hard' => 0],
            ]]],
            'total_questions' => 2,
            'types' => [
                'single_choice' => 1, 'multiple_response' => 1, 'true_false' => 0,
                'short_answer' => 0, 'numeric' => 0, 'open_response' => 0, 'code' => 0,
            ],
        ]))->assertOk();

        $events = $this->events($response->streamedContent());
        $completed = end($events);
        $this->assertSame('completed', $completed['status']);
        $this->assertSame(2, $completed['total_imported']);

        $singleChoice = Question::query()->where('ai_question_id', 'sc-1')->firstOrFail();
        $this->assertSame('single_choice', $singleChoice->type->value);
        $this->assertSame(['correct' => 'Alpha'], $singleChoice->correct_answer);

        $multipleResponse = Question::query()->where('ai_question_id', 'mr-1')->firstOrFail();
        $this->assertSame('multiple_response', $multipleResponse->type->value);
        $this->assertSame(['correct' => ['Alpha', 'Beta']], $multipleResponse->correct_answer);
    }

    public function test_upstream_error_event_is_sanitized_before_forwarding(): void
    {
        Sanctum::actingAs($this->instructor(), ['*']);

        $this->fakeStream($this->sseBodyFrom([
            ['status' => 'init', 'progress' => 5, 'message' => 'Input validation passed.'],
            ['status' => 'error', 'progress' => 100, 'message' => 'Traceback (most recent call last): RuntimeError: boom internal detail'],
        ]));

        $response = $this->postJson('/api/questions/generate-stream', $this->body())->assertOk();
        $events = $this->events($response->streamedContent());

        $errorEvent = end($events);
        $this->assertSame('error', $errorEvent['status']);
        $this->assertSame('upstream_error', $errorEvent['reason']);
        $this->assertStringNotContainsStringIgnoringCase('traceback', $errorEvent['message']);
        $this->assertStringNotContainsStringIgnoringCase('runtimeerror', $errorEvent['message']);
        $this->assertSame(0, Question::query()->count());
    }

    public function test_a_malformed_generated_question_is_reported_via_the_nothing_imported_shape(): void
    {
        Sanctum::actingAs($this->instructor(), ['*']);

        $this->fakeStream($this->sseBodyFrom([
            ['status' => 'completed', 'progress' => 100, 'message' => 'done', 'questions' => [
                $this->qbQuestion(['id' => 'bad-1', 'difficulty' => 'impossible']),
            ]],
        ]));

        $response = $this->postJson('/api/questions/generate-stream', $this->body())->assertOk();
        $events = $this->events($response->streamedContent());

        $final = end($events);
        $this->assertSame('error', $final['status']);
        $this->assertSame('nothing_imported', $final['reason']);
        $this->assertSame(0, Question::query()->count());
    }

    // ---- transport failures -------------------------------------------------

    public function test_connection_failure_emits_an_error_event_not_an_http_error(): void
    {
        Sanctum::actingAs($this->instructor(), ['*']);
        Http::fake(fn () => throw new ConnectionException('cURL error 7: Failed to connect'));

        $response = $this->postJson('/api/questions/generate-stream', $this->body())->assertOk();
        $this->assertStringContainsString('text/event-stream', (string) $response->headers->get('Content-Type'));

        $events = $this->events($response->streamedContent());
        $this->assertCount(1, $events);
        $this->assertSame('error', $events[0]['status']);
        $this->assertSame('unreachable', $events[0]['reason']);
    }

    public function test_service_disabled_emits_an_error_event(): void
    {
        config(['question_bank.enabled' => false]);
        Sanctum::actingAs($this->instructor(), ['*']);

        $response = $this->postJson('/api/questions/generate-stream', $this->body())->assertOk();
        $events = $this->events($response->streamedContent());
        $this->assertSame('error', $events[0]['status']);
        $this->assertSame('disabled', $events[0]['reason']);
        Http::assertNothingSent();
    }

    // ---- request mapping ------------------------------------------------

    public function test_the_stream_endpoint_calls_the_correct_ai_url_with_the_same_payload_shape_as_sync_generation(): void
    {
        $instructor = $this->instructor();
        Sanctum::actingAs($instructor, ['*']);
        $this->fakeStream($this->sseBodyFrom([
            ['status' => 'completed', 'progress' => 100, 'message' => 'done', 'questions' => []],
        ]));

        $this->postJson('/api/questions/generate-stream', $this->body())->assertOk()->streamedContent();

        Http::assertSent(function ($request) use ($instructor) {
            $body = $request->data();

            return $request->url() === 'http://qb.test:8002/api/question-bank/generate-stream'
                && $request->method() === 'POST'
                && $request->hasHeader('X-User-Id', (string) $instructor->id)
                && $body['diploma_id'] === 'ai'
                && $body['question_type_counts'] === ['single_choice' => 1];
        });
    }

    /**
     * Validation-pass Concern 3: the AI service mounts its question-bank
     * router at BOTH `/api` (default `settings.API_V1_STR`, confirmed via
     * AI/QB app/config.py and the service's own .env, which does not
     * override it) and `/api/v1` ("alias prefix for frontend API
     * conventions" — AI/QB app/main.py's own comment) — both are genuine,
     * simultaneously-live routes to the identical handler. This test pins
     * down that Laravel deliberately calls the non-versioned `/api` path
     * (matching generate()/allocate-marks()'s existing convention), so a
     * future edit that "helpfully" switches this to `/api/v1/...` — or
     * vice versa — shows up here as a failing assertion instead of a
     * silent, easy-to-miss route change.
     */
    public function test_the_ai_generate_stream_route_is_the_non_versioned_canonical_path_not_the_v1_alias(): void
    {
        Sanctum::actingAs($this->instructor(), ['*']);
        $this->fakeStream($this->sseBodyFrom([
            ['status' => 'completed', 'progress' => 100, 'message' => 'done', 'questions' => []],
        ]));

        $this->postJson('/api/questions/generate-stream', $this->body())->assertOk()->streamedContent();

        Http::assertSent(fn ($request) => $request->url() === 'http://qb.test:8002/api/question-bank/generate-stream');
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/api/v1/question-bank/generate-stream'));
    }
}
