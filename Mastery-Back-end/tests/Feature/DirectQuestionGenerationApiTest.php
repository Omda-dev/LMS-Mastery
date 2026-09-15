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

/**
 * Phase QB-UX-3: the direct-generation contract moved from a single
 * academic_context.topic_id to academic_context.topics[] (each topic
 * carrying its own session_ids + difficulty). QB-UX-0/3's compatibility
 * search found the only consumers of this endpoint are the frontend
 * (GenerateWithAiModal.jsx, rewritten in this same phase) and this test
 * file — no other real consumer exists, so the old single-topic shape is
 * not carried forward; every fixture here targets the new contract.
 */
class DirectQuestionGenerationApiTest extends TestCase
{
    use RefreshDatabase;

    private AcademicNode $diploma;

    private Topic $topic;

    private Topic $secondTopic;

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
        $this->secondTopic = Topic::query()->create([
            'name' => 'Prompt Engineering',
            'diploma_node_id' => $this->diploma->id,
            'kind' => 'topic', 'status' => 'active', 'display_order' => 2,
        ]);
        DB::table('modules')->insert([
            ['diploma_id' => 'ai', 'module_id' => 1, 'module_name' => 'Generative AI Overview', 'updated_at' => now()],
            ['diploma_id' => 'ai', 'module_id' => 2, 'module_name' => 'Prompt Engineering', 'updated_at' => now()],
        ]);
        DB::table('sessions_chatbot')->insert([
            ['diploma_id' => 'ai', 'module_id' => 1, 'session_id' => '1_0', 'session_name' => 'A', 'updated_at' => now()],
            ['diploma_id' => 'ai', 'module_id' => 1, 'session_id' => '1_1', 'session_name' => 'B', 'updated_at' => now()],
            ['diploma_id' => 'ai', 'module_id' => 2, 'session_id' => '2_0', 'session_name' => 'C', 'updated_at' => now()],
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

    // Plain (non-recursive) array_merge deliberately: every caller always
    // passes a *complete* replacement value for any key it overrides (e.g. a
    // whole session_ids list, including `[]` to mean "clear it"), never a
    // partial one — array_replace_recursive would instead try to deep-merge
    // into an override array, so an override of `[]` would silently leave
    // the base's entries untouched instead of actually clearing them.
    private function topicEntry(array $overrides = []): array
    {
        return array_merge([
            'topic_id' => $this->topic->id,
            'session_ids' => ['1_0'],
            'difficulty' => ['easy' => 2, 'medium' => 1, 'hard' => 1],
        ], $overrides);
    }

    private function body(array $overrides = []): array
    {
        return array_merge([
            'academic_context' => ['topics' => [$this->topicEntry()]],
            'total_questions' => 4,
            'types' => $this->types(['single_choice' => 3, 'true_false' => 1]),
        ], $overrides);
    }

    /**
     * Integration-audit Step 4: all 7 canonical QuestionType keys are always
     * required (each defaulting to 0), matching the AI Question Bank's own
     * documented `question_type_counts` contract (AI/QB
     * app/api/question_bank.py + test_canonical_types_contract.py).
     */
    private function types(array $overrides = []): array
    {
        return array_merge([
            'single_choice' => 0,
            'multiple_response' => 0,
            'true_false' => 0,
            'short_answer' => 0,
            'numeric' => 0,
            'open_response' => 0,
            'code' => 0,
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

    // One (or more) unauthorized topic must fail the whole request — Part D.
    // Since authorization is diploma-scoped (not topic-scoped) and every
    // topic in one request must already share a diploma (see the mixed-
    // diplomas test below), "one unauthorized topic" in practice means the
    // shared diploma itself is outside the instructor's scope — the whole
    // multi-topic request is denied together, nothing is imported.
    public function test_all_topics_from_a_diploma_outside_instructor_scope_rejects_the_whole_request(): void
    {
        $other = AcademicNode::query()->create(['level' => 'diploma', 'title' => 'Full Stack', 'status' => 'active']);
        $foreignA = Topic::query()->create(['name' => 'Foreign A', 'diploma_node_id' => $other->id, 'kind' => 'topic', 'status' => 'active', 'display_order' => 1]);
        $foreignB = Topic::query()->create(['name' => 'Foreign B', 'diploma_node_id' => $other->id, 'kind' => 'topic', 'status' => 'active', 'display_order' => 2]);
        DB::table('modules')->insert([
            ['diploma_id' => 'full_stack', 'module_id' => 1, 'module_name' => 'Foreign A', 'updated_at' => now()],
            ['diploma_id' => 'full_stack', 'module_id' => 2, 'module_name' => 'Foreign B', 'updated_at' => now()],
        ]);
        // The instructor is scoped to $this->diploma ('ai') only, never 'full_stack'.
        Sanctum::actingAs($this->instructor(), ['*']);

        $this->generate($this->body(['academic_context' => ['topics' => [
            $this->topicEntry(['topic_id' => $foreignA->id, 'session_ids' => [], 'difficulty' => ['easy' => 2, 'medium' => 0, 'hard' => 0]]),
            $this->topicEntry(['topic_id' => $foreignB->id, 'session_ids' => [], 'difficulty' => ['easy' => 2, 'medium' => 0, 'hard' => 0]]),
        ]], 'total_questions' => 4, 'types' => $this->types(['single_choice' => 4])]))
            ->assertStatus(403)->assertJsonPath('errors.reason', 'unauthorized_diploma');
        Http::assertNothingSent();
        $this->assertSame(0, Question::query()->count());
    }

    // A structural guard distinct from authorization: even a fully-authorized
    // Academic Administrator cannot mix topics from two different diplomas in
    // one direct-generation request (mirrors the assessment-blueprint path's
    // identical mixed_diplomas guard).
    public function test_topics_spanning_two_diplomas_are_rejected(): void
    {
        $other = AcademicNode::query()->create(['level' => 'diploma', 'title' => 'Full Stack', 'status' => 'active']);
        $foreignTopic = Topic::query()->create(['name' => 'Foreign Topic', 'diploma_node_id' => $other->id, 'kind' => 'topic', 'status' => 'active', 'display_order' => 1]);
        DB::table('modules')->insert(['diploma_id' => 'full_stack', 'module_id' => 1, 'module_name' => 'Foreign Topic', 'updated_at' => now()]);

        $academic = User::factory()->create();
        $academic->assignRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value);
        Sanctum::actingAs($academic, ['*']);

        $this->generate($this->body(['academic_context' => ['topics' => [
            $this->topicEntry(['session_ids' => [], 'difficulty' => ['easy' => 2, 'medium' => 0, 'hard' => 0]]),
            $this->topicEntry(['topic_id' => $foreignTopic->id, 'session_ids' => [], 'difficulty' => ['easy' => 2, 'medium' => 0, 'hard' => 0]]),
        ]], 'total_questions' => 4, 'types' => $this->types(['single_choice' => 4])]))
            ->assertStatus(422)->assertJsonPath('errors.reason', 'mixed_diplomas');
        Http::assertNothingSent();
        $this->assertSame(0, Question::query()->count());
    }

    // ---- validation --------------------------------------------------

    public function test_topic_id_must_exist(): void
    {
        Sanctum::actingAs($this->instructor(), ['*']);
        $this->generate($this->body(['academic_context' => ['topics' => [$this->topicEntry(['topic_id' => '11111111-1111-1111-1111-111111111111'])]]]))
            ->assertStatus(422)->assertJsonValidationErrors('academic_context.topics.0.topic_id');
        Http::assertNothingSent();
    }

    public function test_zero_topics_is_rejected(): void
    {
        Sanctum::actingAs($this->instructor(), ['*']);
        $this->generate($this->body(['academic_context' => ['topics' => []]]))
            ->assertStatus(422)->assertJsonValidationErrors('academic_context.topics');
        Http::assertNothingSent();
    }

    public function test_duplicate_topic_id_is_rejected(): void
    {
        Sanctum::actingAs($this->instructor(), ['*']);
        $this->generate($this->body(['academic_context' => ['topics' => [
            $this->topicEntry(['difficulty' => ['easy' => 2, 'medium' => 1, 'hard' => 1]]),
            $this->topicEntry(['difficulty' => ['easy' => 0, 'medium' => 0, 'hard' => 0]]),
        ]]]))->assertStatus(422)->assertJsonValidationErrors('academic_context.topics.1.topic_id');
        Http::assertNothingSent();
    }

    public function test_a_topic_with_zero_subtotal_is_rejected(): void
    {
        Sanctum::actingAs($this->instructor(), ['*']);
        $this->generate($this->body(['academic_context' => ['topics' => [
            $this->topicEntry(['difficulty' => ['easy' => 4, 'medium' => 0, 'hard' => 0]]),
            $this->topicEntry(['topic_id' => $this->secondTopic->id, 'session_ids' => [], 'difficulty' => ['easy' => 0, 'medium' => 0, 'hard' => 0]]),
        ]]]))->assertStatus(422)->assertJsonValidationErrors('academic_context.topics.1.difficulty');
        Http::assertNothingSent();
    }

    public function test_multiple_valid_topics_are_accepted(): void
    {
        Sanctum::actingAs($this->instructor(), ['*']);
        $this->fakeQb([$this->qbQuestion(['id' => 'm-1'])]);

        $this->generate($this->body(['academic_context' => ['topics' => [
            $this->topicEntry(['difficulty' => ['easy' => 2, 'medium' => 1, 'hard' => 0]]),
            $this->topicEntry(['topic_id' => $this->secondTopic->id, 'session_ids' => [], 'difficulty' => ['easy' => 1, 'medium' => 0, 'hard' => 0]]),
        ]], 'total_questions' => 4, 'types' => $this->types(['single_choice' => 3, 'true_false' => 1])]))
            ->assertStatus(201);
    }

    public function test_requested_session_must_belong_to_its_own_topics_module(): void
    {
        Sanctum::actingAs($this->instructor(), ['*']);
        $this->generate($this->body(['academic_context' => ['topics' => [$this->topicEntry(['session_ids' => ['9_9']])]]]))
            ->assertStatus(422)->assertJsonValidationErrors('academic_context.topics.0.session_ids.0');
        Http::assertNothingSent();
    }

    // Topic A's own sessions are valid on their own, but a session belonging
    // to Topic B's module must never be accepted for Topic A.
    public function test_a_session_from_a_different_topics_module_is_rejected(): void
    {
        Sanctum::actingAs($this->instructor(), ['*']);
        $this->generate($this->body(['academic_context' => ['topics' => [
            // '2_0' belongs to the second topic's module (2), not this one's (1).
            $this->topicEntry(['session_ids' => ['1_0', '2_0']]),
        ]]]))->assertStatus(422)->assertJsonValidationErrors('academic_context.topics.0.session_ids.1');
        Http::assertNothingSent();
    }

    public function test_total_questions_must_be_positive(): void
    {
        Sanctum::actingAs($this->instructor(), ['*']);
        $this->generate($this->body([
            'total_questions' => 0,
            'academic_context' => ['topics' => [$this->topicEntry(['difficulty' => ['easy' => 0, 'medium' => 0, 'hard' => 0]])]],
            'types' => $this->types(),
        ]))->assertStatus(422)->assertJsonValidationErrors('total_questions');
    }

    public function test_difficulty_total_across_topics_must_match_total_questions(): void
    {
        Sanctum::actingAs($this->instructor(), ['*']);
        // Topic subtotal sums to 5 (3+1+1) but total_questions stays 4.
        $this->generate($this->body(['academic_context' => ['topics' => [$this->topicEntry(['difficulty' => ['easy' => 3, 'medium' => 1, 'hard' => 1]])]]]))
            ->assertStatus(422)->assertJsonValidationErrors('academic_context.topics');
        Http::assertNothingSent();
    }

    public function test_type_total_must_match_total_questions(): void
    {
        Sanctum::actingAs($this->instructor(), ['*']);
        $this->generate($this->body(['types' => $this->types(['single_choice' => 1, 'true_false' => 1])])) // sum 2 != 4
            ->assertStatus(422)->assertJsonValidationErrors('types');
    }

    public function test_negative_and_non_integer_counts_are_rejected(): void
    {
        Sanctum::actingAs($this->instructor(), ['*']);
        $this->generate($this->body(['academic_context' => ['topics' => [$this->topicEntry(['difficulty' => ['easy' => -1, 'medium' => 1, 'hard' => 1]])]]]))
            ->assertStatus(422)->assertJsonValidationErrors('academic_context.topics.0.difficulty.easy');
        $this->generate($this->body(['types' => $this->types(['single_choice' => 'abc', 'true_false' => 1])]))
            ->assertStatus(422)->assertJsonValidationErrors('types.single_choice');
        $this->generate($this->body(['total_questions' => 2.5]))
            ->assertStatus(422)->assertJsonValidationErrors('total_questions');
    }

    public function test_unrecognized_type_keys_are_rejected(): void
    {
        Sanctum::actingAs($this->instructor(), ['*']);
        $this->generate($this->body(['types' => array_merge($this->types(['single_choice' => 3, 'true_false' => 1]), ['unicorn' => 2])]))
            ->assertStatus(422)->assertJsonValidationErrors('types');
        Http::assertNothingSent();
    }

    /**
     * Integration-audit Step 4 regression: the OLD coarse AI wire vocabulary
     * ("mcq"/"essay"/"coding") is no longer a valid `types` key — the
     * contract is canonical Laravel type names only. This is deliberately
     * different from before this fix, where "mcq"/"true_false"/"essay" were
     * the only accepted keys.
     */
    public function test_old_coarse_ai_vocabulary_is_no_longer_accepted(): void
    {
        Sanctum::actingAs($this->instructor(), ['*']);
        // Sending the old coarse keys leaves every canonical `types.*` key
        // unset, so each fails its own `required` rule.
        $this->generate($this->body(['types' => ['mcq' => 3, 'true_false' => 1, 'essay' => 0]]))
            ->assertStatus(422)->assertJsonValidationErrors('types.single_choice');
        Http::assertNothingSent();
    }

    /**
     * Integration-audit Step 4: every one of the 7 canonical types can now be
     * deliberately requested — including code, numeric, short_answer, and
     * multiple_response independently of single_choice.
     */
    public function test_all_seven_canonical_types_can_be_requested_together(): void
    {
        // This scenario deliberately needs 7 questions in one request (one
        // per canonical type) — unrelated to the 5-per-60s AI generation
        // quota (AiGenerationQuotaTest), so this test's own user gets a
        // config-local, higher limit rather than weakening the quota itself.
        config(['question_bank.ai_generation_quota.limit' => 10]);
        Sanctum::actingAs($this->instructor(), ['*']);
        $this->fakeQb([$this->qbQuestion(['id' => 'all-7'])]);

        $this->generate($this->body([
            'academic_context' => ['topics' => [$this->topicEntry(['difficulty' => ['easy' => 3, 'medium' => 2, 'hard' => 2]])]],
            'total_questions' => 7,
            'types' => $this->types([
                'single_choice' => 1, 'multiple_response' => 1, 'true_false' => 1,
                'short_answer' => 1, 'numeric' => 1, 'open_response' => 1, 'code' => 1,
            ]),
        ]))->assertStatus(201);

        Http::assertSent(fn ($request) => $request->data()['question_type_counts'] === [
            'single_choice' => 1, 'multiple_response' => 1, 'true_false' => 1,
            'short_answer' => 1, 'numeric' => 1, 'open_response' => 1, 'code' => 1,
        ]);
    }

    // ---- payload mapping -------------------------------------------

    public function test_payload_maps_frontend_terms_to_the_ai_contract(): void
    {
        // 6 questions in one request — unrelated to the 5-per-60s AI
        // generation quota, see the same note above.
        config(['question_bank.ai_generation_quota.limit' => 10]);
        $instructor = $this->instructor();
        Sanctum::actingAs($instructor, ['*']);
        $this->fakeQb([$this->qbQuestion(['id' => 'd-1'])]);

        $this->generate($this->body([
            'academic_context' => ['topics' => [$this->topicEntry([
                'session_ids' => ['1_0', '1_1'],
                'difficulty' => ['easy' => 1, 'medium' => 3, 'hard' => 2],
            ])]],
            'total_questions' => 6,
            'types' => $this->types(['single_choice' => 4, 'true_false' => 1, 'open_response' => 1]),
        ]))->assertStatus(201);

        Http::assertSent(function ($request) use ($instructor) {
            $b = $request->data();

            return $request->url() === 'http://qb.test:8002/api/question-bank/generate'
                && $request->method() === 'POST'
                && $request->hasHeader('X-User-Id', (string) $instructor->id)
                && $b['diploma_id'] === 'ai'
                && count($b['modules']) === 1
                && $b['modules'][0]['module_id'] === '1'
                && $b['modules'][0]['module_name'] === 'Generative AI Overview'
                && $b['modules'][0]['easy'] === 1
                && $b['modules'][0]['normal'] === 3   // frontend "medium" -> AI "normal"
                && $b['modules'][0]['hard'] === 2
                && $b['modules'][0]['session_ids'] === ['1_0', '1_1']
                // canonical type names pass through unchanged — no more mcq/essay collapsing
                && $b['question_type_counts'] === ['single_choice' => 4, 'true_false' => 1, 'open_response' => 1];
        });
    }

    // Part S: "medium maps to normal in AI payload" + 2 modules produced, one
    // per topic, each carrying its OWN difficulty and its OWN session_ids —
    // no cross-topic bleed, no Laravel-invented distribution.
    public function test_two_topics_produce_two_modules_with_independent_difficulty_and_sessions(): void
    {
        $instructor = $this->instructor();
        Sanctum::actingAs($instructor, ['*']);
        $this->fakeQb([$this->qbQuestion(['id' => 'two-1']), $this->qbQuestion(['id' => 'two-2', 'module_id' => '2'])]);

        $this->generate($this->body(['academic_context' => ['topics' => [
            $this->topicEntry(['session_ids' => ['1_0', '1_1'], 'difficulty' => ['easy' => 2, 'medium' => 1, 'hard' => 0]]),
            $this->topicEntry(['topic_id' => $this->secondTopic->id, 'session_ids' => [], 'difficulty' => ['easy' => 0, 'medium' => 1, 'hard' => 1]]),
        ]], 'total_questions' => 5, 'types' => $this->types(['single_choice' => 3, 'true_false' => 2])]))
            ->assertStatus(201);

        Http::assertSent(function ($request) {
            $b = $request->data();
            if (count($b['modules']) !== 2) {
                return false;
            }
            $byId = collect($b['modules'])->keyBy('module_id');

            return $byId['1']['easy'] === 2 && $byId['1']['normal'] === 1 && $byId['1']['hard'] === 0
                && $byId['1']['session_ids'] === ['1_0', '1_1']
                && $byId['2']['easy'] === 0 && $byId['2']['normal'] === 1 && $byId['2']['hard'] === 1
                && $byId['2']['session_ids'] === [] // empty selection = every session in that topic's module
                && $b['question_type_counts'] === ['single_choice' => 3, 'true_false' => 2]; // global map, sent once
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

    // ---- import / generation acceptance workflow --------------------

    /**
     * Generation-acceptance workflow: direct generation (this endpoint)
     * deliberately imports as DRAFT, not IN_REVIEW — a genuine behavior
     * change from before this workflow existed. The assessment-driven
     * endpoint (AiQuestionGenerationApiTest) is unaffected and still imports
     * straight to IN_REVIEW; see DirectQuestionGenerationController's class
     * docblock for why the two intentionally differ.
     */
    public function test_imported_question_is_ai_draft_with_correct_topic(): void
    {
        $instructor = $this->instructor();
        Sanctum::actingAs($instructor, ['*']);
        $this->fakeQb([$this->qbQuestion(['id' => 'd-1', 'difficulty' => 'normal'])]);

        $this->generate()->assertStatus(201);

        $q = Question::query()->where('ai_question_id', 'd-1')->firstOrFail();
        $this->assertSame('ai', $q->source->value);
        $this->assertSame('draft', $q->status->value);
        $this->assertSame('medium', $q->difficulty->value);
        $this->assertSame($this->topic->id, $q->topic_id);
        $this->assertSame((int) $instructor->id, (int) $q->created_by);
    }

    // Part S / QB-UX-0's explicit ask: a genuine N>1 direct-path regression —
    // both topics' questions import with the CORRECT canonical topic each,
    // matched by the AI response's own module_id, not by request order.
    public function test_multi_topic_response_imports_questions_from_both_topics_with_correct_canonical_topics(): void
    {
        $instructor = $this->instructor();
        Sanctum::actingAs($instructor, ['*']);
        // Response order deliberately reversed vs. request order, to prove
        // topic resolution follows the AI response's module_id, not position.
        $this->fakeQb([
            $this->qbQuestion(['id' => 'topic-b-q', 'module_id' => '2']),
            $this->qbQuestion(['id' => 'topic-a-q', 'module_id' => '1']),
        ]);

        $this->generate($this->body(['academic_context' => ['topics' => [
            $this->topicEntry(['difficulty' => ['easy' => 2, 'medium' => 0, 'hard' => 0]]),
            $this->topicEntry(['topic_id' => $this->secondTopic->id, 'session_ids' => [], 'difficulty' => ['easy' => 2, 'medium' => 0, 'hard' => 0]]),
        ]], 'total_questions' => 4, 'types' => $this->types(['single_choice' => 4])]))
            ->assertStatus(201)
            ->assertJsonPath('data.total_imported', 2);

        $fromA = Question::query()->where('ai_question_id', 'topic-a-q')->firstOrFail();
        $fromB = Question::query()->where('ai_question_id', 'topic-b-q')->firstOrFail();
        $this->assertSame($this->topic->id, $fromA->topic_id);
        $this->assertSame($this->secondTopic->id, $fromB->topic_id);
        $this->assertSame('draft', $fromA->status->value);
        $this->assertSame('draft', $fromB->status->value);
        $this->assertSame('ai', $fromA->source->value);
        $this->assertSame('ai', $fromB->source->value);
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
          ->assertJsonPath('data.questions.0.status', 'draft');
    }
}
