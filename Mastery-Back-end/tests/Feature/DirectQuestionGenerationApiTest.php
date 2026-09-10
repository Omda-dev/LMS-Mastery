<?php

namespace Tests\Feature;

use App\Enums\QuestionStatus;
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

class DirectQuestionGenerationApiTest extends TestCase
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
        DB::table('sessions_chatbot')->insert([
            ['diploma_id' => 'ai', 'module_id' => 1, 'session_id' => '1_0', 'session_name' => 'A', 'updated_at' => now()],
            ['diploma_id' => 'ai', 'module_id' => 1, 'session_id' => '1_1', 'session_name' => 'B', 'updated_at' => now()],
        ]);
    }

    private function instructor(bool $scoped = true, ?AcademicNode $diploma = null): User
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::INSTRUCTOR->value);
        if ($scoped) {
            AcademicScopeAssignment::query()->create([
                'user_id' => $user->id,
                'diploma_node_id' => ($diploma ?? $this->diploma)->id,
                'group_id' => null,
            ]);
        }

        return $user;
    }

    private function body(array $overrides = []): array
    {
        return array_replace_recursive([
            'academic_context' => ['topic_id' => $this->topic->id, 'session_ids' => ['1_0']],
            'total_questions' => 4,
            'difficulty' => ['easy' => 2, 'medium' => 1, 'hard' => 1],
            'types' => ['mcq' => 3, 'true_false' => 1, 'essay' => 0],
        ], $overrides);
    }

    private function fakeQb(array $questions, int $status = 201): void
    {
        Http::fake(['*/api/question-bank/generate' => Http::response([
            'status' => 'success', 'total_generated' => count($questions), 'questions' => $questions,
        ], $status)]);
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

    private function generate(array $body = null)
    {
        return $this->postJson('/api/questions/generate', $body ?? $this->body());
    }

    // ---- authorization ------------------------------------------------

    public function test_a_scoped_instructor_can_generate_directly(): void
    {
        Sanctum::actingAs($this->instructor(), ['*']);
        $this->fakeQb([$this->qbQuestion(['id' => 'd-1'])]);

        $this->generate()->assertStatus(201)->assertJsonPath('data.total_imported', 1);
        $this->assertSame(1, Question::query()->where('ai_question_id', 'd-1')->count());
    }

    public function test_an_unscoped_instructor_is_denied(): void
    {
        Sanctum::actingAs($this->instructor(scoped: false), ['*']);

        $this->generate()->assertStatus(403)->assertJsonPath('errors.reason', 'unauthorized_diploma');
        Http::assertNothingSent();
    }

    public function test_an_instructor_scoped_to_another_diploma_is_denied(): void
    {
        $other = AcademicNode::query()->create(['level' => 'diploma', 'title' => 'Full Stack', 'status' => 'active']);
        Sanctum::actingAs($this->instructor(scoped: true, diploma: $other), ['*']);

        $this->generate()->assertStatus(403)->assertJsonPath('errors.reason', 'unauthorized_diploma');
        Http::assertNothingSent();
    }

    public function test_an_academic_administrator_can_generate(): void
    {
        $academic = User::factory()->create();
        $academic->assignRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value);
        Sanctum::actingAs($academic, ['*']);
        $this->fakeQb([$this->qbQuestion(['id' => 'd-a1'])]);

        $this->generate()->assertStatus(201);
    }

    public function test_a_system_administrator_cannot_generate(): void
    {
        // QuestionPolicy::create grants only Instructor|Academic Administrator (+ content.create).
        $system = User::factory()->create();
        $system->assignRole(RoleEnum::SYSTEM_ADMINISTRATOR->value);
        Sanctum::actingAs($system, ['*']);

        $this->generate()->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_a_content_reviewer_cannot_generate(): void
    {
        $reviewer = User::factory()->create();
        $reviewer->assignRole(RoleEnum::CONTENT_REVIEWER->value);
        Sanctum::actingAs($reviewer, ['*']);

        $this->generate()->assertForbidden();
        Http::assertNothingSent();
    }

    // ---- validation --------------------------------------------------

    public function test_topic_id_must_exist(): void
    {
        Sanctum::actingAs($this->instructor(), ['*']);
        $this->generate($this->body(['academic_context' => ['topic_id' => '11111111-1111-1111-1111-111111111111']]))
            ->assertStatus(422)->assertJsonValidationErrors('academic_context.topic_id');
        Http::assertNothingSent();
    }

    public function test_requested_session_must_belong_to_the_module(): void
    {
        Sanctum::actingAs($this->instructor(), ['*']);
        $this->generate($this->body(['academic_context' => ['topic_id' => $this->topic->id, 'session_ids' => ['9_9']]]))
            ->assertStatus(422)->assertJsonPath('errors.reason', 'sessions_outside_module');
        Http::assertNothingSent();
    }

    public function test_total_questions_must_be_positive(): void
    {
        Sanctum::actingAs($this->instructor(), ['*']);
        $this->generate($this->body(['total_questions' => 0, 'difficulty' => ['easy' => 0, 'medium' => 0, 'hard' => 0], 'types' => ['mcq' => 0, 'true_false' => 0, 'essay' => 0]]))
            ->assertStatus(422)->assertJsonValidationErrors('total_questions');
    }

    public function test_difficulty_total_must_match_total_questions(): void
    {
        Sanctum::actingAs($this->instructor(), ['*']);
        $this->generate($this->body(['difficulty' => ['easy' => 3, 'medium' => 1, 'hard' => 1]])) // sum 5 != 4
            ->assertStatus(422)->assertJsonValidationErrors('difficulty');
        Http::assertNothingSent();
    }

    public function test_type_total_must_match_total_questions(): void
    {
        Sanctum::actingAs($this->instructor(), ['*']);
        $this->generate($this->body(['types' => ['mcq' => 1, 'true_false' => 1, 'essay' => 0]])) // sum 2 != 4
            ->assertStatus(422)->assertJsonValidationErrors('types');
    }

    public function test_negative_and_non_integer_counts_are_rejected(): void
    {
        Sanctum::actingAs($this->instructor(), ['*']);
        $this->generate($this->body(['difficulty' => ['easy' => -1, 'medium' => 1, 'hard' => 1]]))
            ->assertStatus(422)->assertJsonValidationErrors('difficulty.easy');
        $this->generate($this->body(['types' => ['mcq' => 'abc', 'true_false' => 1, 'essay' => 0]]))
            ->assertStatus(422)->assertJsonValidationErrors('types.mcq');
        $this->generate($this->body(['total_questions' => 2.5]))
            ->assertStatus(422)->assertJsonValidationErrors('total_questions');
    }

    public function test_coding_or_unknown_types_are_rejected(): void
    {
        Sanctum::actingAs($this->instructor(), ['*']);
        $this->generate($this->body(['types' => ['mcq' => 3, 'true_false' => 1, 'essay' => 0, 'coding' => 2]]))
            ->assertStatus(422)->assertJsonValidationErrors('types');
        Http::assertNothingSent();
    }

    // ---- payload mapping -------------------------------------------

    public function test_payload_maps_frontend_terms_to_the_ai_contract(): void
    {
        $instructor = $this->instructor();
        Sanctum::actingAs($instructor, ['*']);
        $this->fakeQb([$this->qbQuestion(['id' => 'd-1'])]);

        $this->generate($this->body([
            'academic_context' => ['topic_id' => $this->topic->id, 'session_ids' => ['1_0', '1_1']],
            'total_questions' => 6,
            'difficulty' => ['easy' => 1, 'medium' => 3, 'hard' => 2],
            'types' => ['mcq' => 4, 'true_false' => 1, 'essay' => 1],
        ]))->assertStatus(201);

        Http::assertSent(function ($request) use ($instructor) {
            $b = $request->data();

            return $request->url() === 'http://qb.test:8002/api/question-bank/generate'
                && $request->method() === 'POST'
                && $request->hasHeader('X-User-Id', (string) $instructor->id)
                && $b['diploma_id'] === 'ai'
                && $b['modules'][0]['module_id'] === '1'
                && $b['modules'][0]['module_name'] === 'Generative AI Overview'
                && $b['modules'][0]['easy'] === 1
                && $b['modules'][0]['normal'] === 3   // frontend "medium" -> AI "normal"
                && $b['modules'][0]['hard'] === 2
                && $b['modules'][0]['session_ids'] === ['1_0', '1_1']
                && $b['question_type_counts'] === ['mcq' => 4, 'true_false' => 1, 'essay' => 1]
                && ! array_key_exists('coding', $b['question_type_counts']);
        });
    }

    public function test_frontend_never_sees_ai_terminology(): void
    {
        Sanctum::actingAs($this->instructor(), ['*']);
        $this->fakeQb([$this->qbQuestion(['id' => 'd-1', 'difficulty' => 'normal'])]);

        $response = $this->generate()->assertStatus(201);
        $body = $response->getContent();
        $this->assertStringNotContainsString('"normal"', $body);
        $this->assertSame('medium', $response->json('data.questions.0.difficulty'));
    }

    // ---- import / governance --------------------------------------

    public function test_imported_question_is_ai_in_review_with_correct_topic(): void
    {
        $instructor = $this->instructor();
        Sanctum::actingAs($instructor, ['*']);
        $this->fakeQb([$this->qbQuestion(['id' => 'd-1', 'difficulty' => 'normal'])]);

        $this->generate()->assertStatus(201);

        $q = Question::query()->where('ai_question_id', 'd-1')->firstOrFail();
        $this->assertSame('ai', $q->source->value);
        $this->assertSame('in_review', $q->status->value);
        $this->assertSame('medium', $q->difficulty->value);
        $this->assertSame($this->topic->id, $q->topic_id);
        $this->assertSame((int) $instructor->id, (int) $q->created_by);
    }

    public function test_an_existing_ai_question_id_is_not_mutated(): void
    {
        $instructor = $this->instructor();
        Sanctum::actingAs($instructor, ['*']);

        Http::fakeSequence('*/api/question-bank/generate')
            ->push(['status' => 'success', 'questions' => [$this->qbQuestion(['id' => 'd-keep', 'question_text' => 'Original', 'difficulty' => 'easy'])]], 201)
            ->push(['status' => 'success', 'questions' => [$this->qbQuestion(['id' => 'd-keep', 'question_text' => 'CHANGED', 'difficulty' => 'hard'])]], 201);

        $this->generate()->assertStatus(201);
        $first = Question::query()->where('ai_question_id', 'd-keep')->firstOrFail();

        $this->generate()->assertStatus(200)->assertJsonPath('data.skipped.0.reason', 'already_imported');

        $reloaded = $first->fresh();
        $this->assertSame('Original', $reloaded->content);
        $this->assertSame('easy', $reloaded->difficulty->value);
        $this->assertSame(1, Question::query()->where('ai_question_id', 'd-keep')->count());
    }

    public function test_an_approved_existing_ai_question_is_not_reset(): void
    {
        $instructor = $this->instructor();
        Sanctum::actingAs($instructor, ['*']);
        $this->fakeQb([$this->qbQuestion(['id' => 'd-appr'])]);
        $this->generate()->assertStatus(201);

        $q = Question::query()->where('ai_question_id', 'd-appr')->firstOrFail();
        $q->update(['status' => QuestionStatus::APPROVED, 'reviewed_by' => $instructor->id, 'reviewed_at' => now()]);

        Sanctum::actingAs($instructor, ['*']);
        $this->fakeQb([$this->qbQuestion(['id' => 'd-appr', 'difficulty' => 'hard', 'question_text' => 'changed'])]);
        $this->generate()->assertStatus(200)->assertJsonPath('data.skipped.0.status', 'approved');

        $this->assertSame('approved', $q->fresh()->status->value);
        $this->assertNotSame('changed', $q->fresh()->content);
    }

    public function test_partial_success_reports_imported_and_skipped(): void
    {
        Sanctum::actingAs($this->instructor(), ['*']);
        $this->fakeQb([
            $this->qbQuestion(['id' => 'ok', 'answer' => 'Alpha']),
            $this->qbQuestion(['id' => 'bad', 'difficulty' => 'nope']),
            $this->qbQuestion(['id' => 'code', 'type' => 'coding']),
        ]);

        $this->generate()->assertStatus(201)
            ->assertJsonPath('data.total_generated', 3)
            ->assertJsonPath('data.total_imported', 1)
            ->assertJsonPath('data.total_skipped', 2);
        $this->assertSame(1, Question::query()->where('source', 'ai')->count());
    }

    public function test_already_imported_only_response_is_a_benign_noop(): void
    {
        $instructor = $this->instructor();
        Sanctum::actingAs($instructor, ['*']);
        Http::fakeSequence('*/api/question-bank/generate')
            ->push(['status' => 'success', 'questions' => [$this->qbQuestion(['id' => 'd-b'])]], 201)
            ->push(['status' => 'success', 'questions' => [$this->qbQuestion(['id' => 'd-b'])]], 201);

        $this->generate()->assertStatus(201);
        $this->generate()->assertStatus(200)
            ->assertJsonPath('data.total_imported', 0)
            ->assertJsonPath('data.skipped.0.reason', 'already_imported');
    }

    public function test_zero_importable_questions_returns_nothing_imported(): void
    {
        Sanctum::actingAs($this->instructor(), ['*']);
        $this->fakeQb([
            $this->qbQuestion(['id' => 'c1', 'type' => 'coding']),
            $this->qbQuestion(['id' => 'c2', 'difficulty' => 'nope']),
        ]);

        $this->generate()->assertStatus(422)
            ->assertJsonPath('errors.reason', 'nothing_imported')
            ->assertJsonPath('errors.total_imported', 0);
        $this->assertSame(0, Question::query()->where('source', 'ai')->count());
    }

    // ---- transport errors ----------------------------------------

    public function test_service_disabled_is_handled(): void
    {
        config(['question_bank.enabled' => false]);
        Sanctum::actingAs($this->instructor(), ['*']);

        $this->generate()->assertStatus(503)->assertJsonPath('errors.reason', 'disabled');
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

        $this->generate()->assertStatus(503)->assertJsonPath('errors.reason', 'unreachable');
        $this->assertSame(1, $calls);
    }

    public function test_timeout_is_handled(): void
    {
        Sanctum::actingAs($this->instructor(), ['*']);
        Http::fake(fn () => throw new ConnectionException('cURL error 28: Operation timed out'));

        $this->generate()->assertStatus(504)->assertJsonPath('errors.reason', 'timeout');
    }

    public function test_upstream_error_does_not_leak_the_fastapi_body(): void
    {
        Sanctum::actingAs($this->instructor(), ['*']);
        Http::fake(['*/api/question-bank/generate' => Http::response(['detail' => 'Traceback ... RuntimeError: boom'], 500)]);

        $response = $this->generate()->assertStatus(502)->assertJsonPath('errors.reason', 'bad_response');
        $this->assertStringNotContainsStringIgnoringCase('traceback', $response->getContent());
        Http::assertSentCount(1);
    }

    public function test_response_shape_matches_the_assessment_endpoint(): void
    {
        Sanctum::actingAs($this->instructor(), ['*']);
        $this->fakeQb([$this->qbQuestion(['id' => 'd-1', 'answer' => 'Alpha'])]);

        $this->generate()->assertStatus(201)->assertJsonStructure([
            'success', 'message',
            'data' => [
                'total_requested', 'total_generated', 'total_imported', 'total_skipped', 'skipped',
                'questions' => [['id', 'ai_question_id', 'text', 'type', 'difficulty', 'status', 'source']],
            ],
        ])->assertJsonPath('data.questions.0.source', 'ai')
          ->assertJsonPath('data.questions.0.status', 'in_review');
    }
}
