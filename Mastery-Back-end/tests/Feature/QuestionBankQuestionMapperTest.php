<?php

namespace Tests\Feature;

use App\Exceptions\QuestionBankMappingException;
use App\Models\Question;
use App\Models\Topic;
use App\Services\AI\QuestionBankQuestionMapper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class QuestionBankQuestionMapperTest extends TestCase
{
    use RefreshDatabase;

    private QuestionBankQuestionMapper $mapper;

    private Topic $topic;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mapper = app(QuestionBankQuestionMapper::class);
        $this->topic = Topic::query()->create(['name' => 'Attention Mechanisms', 'kind' => 'topic', 'status' => 'active']);
    }

    /** @param array<string, mixed> $overrides */
    private function qb(array $overrides = []): array
    {
        return array_merge([
            'id' => 'qb-'.fake()->uuid(),
            'module_id' => '1',
            'session_id' => '1_0',
            'type' => 'mcq',
            'difficulty' => 'normal',
            'mark' => 2,
            'question_text' => 'What is self-attention?',
            'answer' => 'A weighting of value vectors',
            'options' => ['A weighting of value vectors', 'A pooling layer', 'A tokenizer'],
            'explanation' => 'Grounded explanation.',
            'coding_config' => null,
            'source_chunk_ids' => ['c1'],
            'status' => 'draft',
        ], $overrides);
    }

    public function test_difficulty_easy_normal_hard_map_to_easy_medium_hard(): void
    {
        $this->assertSame('easy', $this->mapper->toAttributes($this->qb(['difficulty' => 'easy']), $this->topic)['difficulty']);
        $this->assertSame('medium', $this->mapper->toAttributes($this->qb(['difficulty' => 'normal']), $this->topic)['difficulty']);
        $this->assertSame('hard', $this->mapper->toAttributes($this->qb(['difficulty' => 'hard']), $this->topic)['difficulty']);
    }

    public function test_unknown_difficulty_is_rejected(): void
    {
        try {
            $this->mapper->toAttributes($this->qb(['difficulty' => 'trivial']), $this->topic);
            $this->fail('Expected QuestionBankMappingException');
        } catch (QuestionBankMappingException $e) {
            $this->assertSame('unknown_difficulty', $e->reason);
        }
    }

    /**
     * Integration-audit Step 3: `type=coding`/`subtype=code` questions are no
     * longer dropped — they map to Laravel's canonical CODE type using the
     * exact `{starter_code, rubric}` shape manual authoring already writes,
     * with the AI's richer `coding_config` and reference solution preserved
     * alongside it. No execution/grading behaviour is added by this fix.
     */
    public function test_coding_questions_are_now_supported_and_mapped_to_code_type(): void
    {
        $this->assertTrue($this->mapper->supports($this->qb(['type' => 'coding', 'subtype' => 'code'])));

        $attrs = $this->mapper->toAttributes($this->qb([
            'type' => 'coding',
            'subtype' => 'code',
            'answer' => 'def word_count(words):\n    return {w: words.count(w) for w in set(words)}',
            'options' => [],
            'rubric' => ['criteria' => ['Correct output', 'Handles edge cases']],
            'coding_config' => [
                'language' => 'python',
                'starter_code' => 'def word_count(words):\n    pass\n',
                'requirements' => ['Use a dict comprehension'],
            ],
        ]), $this->topic);

        $this->assertSame('code', $attrs['type']);
        $this->assertNull($attrs['options']);
        $this->assertSame('def word_count(words):\n    pass\n', $attrs['correct_answer']['starter_code']);
        $this->assertSame("- Correct output\n- Handles edge cases", $attrs['correct_answer']['rubric']);
        $this->assertSame('python', $attrs['correct_answer']['coding_config']['language']);
        $this->assertStringContainsString('word_count', $attrs['correct_answer']['reference_solution']);
    }

    public function test_coding_question_with_a_plain_string_rubric_is_preserved_as_is(): void
    {
        $attrs = $this->mapper->toAttributes($this->qb([
            'type' => 'coding',
            'subtype' => 'code',
            'answer' => 'def f(): return 1',
            'options' => [],
            'rubric' => 'Award full marks only if the function returns 1.',
            'coding_config' => ['language' => 'python', 'starter_code' => ''],
        ]), $this->topic);

        $this->assertSame('Award full marks only if the function returns 1.', $attrs['correct_answer']['rubric']);
        $this->assertSame('', $attrs['correct_answer']['starter_code']);
    }

    public function test_coding_question_with_no_usable_rubric_is_rejected(): void
    {
        try {
            $this->mapper->toAttributes($this->qb([
                'type' => 'coding',
                'subtype' => 'code',
                'answer' => 'def f(): return 1',
                'options' => [],
                'rubric' => null,
                'coding_config' => ['language' => 'python', 'starter_code' => ''],
            ]), $this->topic);
            $this->fail('Expected QuestionBankMappingException');
        } catch (QuestionBankMappingException $e) {
            $this->assertSame('unresolvable_answer', $e->reason);
        }
    }

    public function test_maps_source_status_and_ai_question_id(): void
    {
        $attrs = $this->mapper->toAttributes($this->qb(['id' => 'qb-42']), $this->topic, createdBy: 7);

        $this->assertSame('ai', $attrs['source']);
        $this->assertSame('in_review', $attrs['status']);
        $this->assertSame('qb-42', $attrs['ai_question_id']);
        $this->assertSame($this->topic->id, $attrs['topic_id']);
        $this->assertSame(7, $attrs['created_by']);
    }

    public function test_mcq_single_choice_from_exact_option_text(): void
    {
        $attrs = $this->mapper->toAttributes($this->qb([
            'options' => ['Paris', 'London', 'Rome'],
            'answer' => 'London',
        ]), $this->topic);

        $this->assertSame('single_choice', $attrs['type']);
        $this->assertSame(['Paris', 'London', 'Rome'], $attrs['options']);
        $this->assertSame(['correct' => 'London'], $attrs['correct_answer']);
    }

    public function test_mcq_single_choice_from_letter_answer(): void
    {
        $attrs = $this->mapper->toAttributes($this->qb([
            'options' => ['Paris', 'London', 'Rome'],
            'answer' => 'C',
        ]), $this->topic);

        $this->assertSame('single_choice', $attrs['type']);
        $this->assertSame(['correct' => 'Rome'], $attrs['correct_answer']);
    }

    public function test_mcq_multiple_response_from_joined_answer(): void
    {
        $attrs = $this->mapper->toAttributes($this->qb([
            'options' => ['Query', 'Key', 'Value', 'Gradient'],
            'answer' => 'Query; Key; Value',
        ]), $this->topic);

        $this->assertSame('multiple_response', $attrs['type']);
        $this->assertSame(['correct' => ['Query', 'Key', 'Value']], $attrs['correct_answer']);
    }

    /**
     * Bug fix regression: AI/QB's real /generate response sends `answer` as
     * a genuine JSON array for subtype=multiple_response (confirmed by
     * reading AI/QB app/api/question_bank.py's _format_generated_questions()
     * directly) — never the "; "-joined string the test above covers. Before
     * this fix, `(string) $rawAnswer` on a native PHP array corrupted it to
     * the literal text "Array", which could never resolve against any real
     * option and (in a real HTTP request, where the resulting PHP warning
     * escalates to an uncaught ErrorException) surfaced to students as
     * "Question Bank generation failed unexpectedly."
     */
    public function test_mcq_multiple_response_from_a_real_ai_shaped_array_answer(): void
    {
        $attrs = $this->mapper->toAttributes($this->qb([
            'type' => 'mcq',
            'subtype' => 'multiple_response',
            'options' => ['Query', 'Key', 'Value', 'Gradient'],
            'answer' => ['Query', 'Key', 'Value'],
        ]), $this->topic);

        $this->assertSame('multiple_response', $attrs['type']);
        $this->assertSame(['correct' => ['Query', 'Key', 'Value']], $attrs['correct_answer']);
    }

    /**
     * An array answer is an explicit, unambiguous signal — unlike the
     * ambiguous joined-string path, it must never silently degrade. Every
     * element must resolve or the whole item is rejected.
     */
    public function test_an_invalid_option_inside_an_array_answer_is_still_rejected(): void
    {
        try {
            $this->mapper->toAttributes($this->qb([
                'type' => 'mcq',
                'subtype' => 'multiple_response',
                'options' => ['Query', 'Key', 'Value', 'Gradient'],
                'answer' => ['Query', 'Not An Option'],
            ]), $this->topic);
            $this->fail('Expected QuestionBankMappingException');
        } catch (QuestionBankMappingException $e) {
            $this->assertSame('unresolvable_answer', $e->reason);
            $this->assertStringContainsString('Not An Option', $e->getMessage());
        }
    }

    /**
     * An array with exactly one resolvable, non-duplicate answer degrades
     * to single_choice — mirroring the joined-string path's own
     * under-two-parts fallback, never a crash.
     */
    public function test_an_array_answer_with_only_one_distinct_option_becomes_single_choice(): void
    {
        $attrs = $this->mapper->toAttributes($this->qb([
            'type' => 'mcq',
            'subtype' => 'multiple_response',
            'options' => ['Query', 'Key', 'Value', 'Gradient'],
            'answer' => ['Query', 'Query'],
        ]), $this->topic);

        $this->assertSame('single_choice', $attrs['type']);
        $this->assertSame(['correct' => 'Query'], $attrs['correct_answer']);
    }

    public function test_an_empty_array_answer_is_rejected(): void
    {
        try {
            $this->mapper->toAttributes($this->qb([
                'type' => 'mcq',
                'subtype' => 'multiple_response',
                'options' => ['Query', 'Key', 'Value', 'Gradient'],
                'answer' => [],
            ]), $this->topic);
            $this->fail('Expected QuestionBankMappingException');
        } catch (QuestionBankMappingException $e) {
            $this->assertSame('unresolvable_answer', $e->reason);
        }
    }

    /** Regression guard: single_choice with a plain string answer is completely unaffected by this fix. */
    public function test_single_choice_with_a_plain_string_answer_is_unaffected(): void
    {
        $attrs = $this->mapper->toAttributes($this->qb([
            'type' => 'mcq',
            'options' => ['A weighting of value vectors', 'A pooling layer', 'A tokenizer'],
            'answer' => 'A weighting of value vectors',
        ]), $this->topic);

        $this->assertSame('single_choice', $attrs['type']);
        $this->assertSame(['correct' => 'A weighting of value vectors'], $attrs['correct_answer']);
    }

    public function test_unresolvable_mcq_answer_is_rejected(): void
    {
        try {
            $this->mapper->toAttributes($this->qb(['options' => ['A', 'B'], 'answer' => 'Z']), $this->topic);
            $this->fail('Expected QuestionBankMappingException');
        } catch (QuestionBankMappingException $e) {
            $this->assertSame('unresolvable_answer', $e->reason);
        }
    }

    public function test_true_false_answer_is_parsed_to_a_boolean(): void
    {
        $this->assertSame(
            ['correct' => true],
            $this->mapper->toAttributes($this->qb(['type' => 'true_false', 'answer' => 'True', 'options' => []]), $this->topic)['correct_answer'],
        );
        $this->assertSame(
            ['correct' => false],
            $this->mapper->toAttributes($this->qb(['type' => 'true_false', 'answer' => 'false', 'options' => []]), $this->topic)['correct_answer'],
        );
    }

    public function test_essay_maps_to_open_response_with_a_model_answer(): void
    {
        $attrs = $this->mapper->toAttributes($this->qb([
            'type' => 'essay',
            'answer' => 'A reference answer about attention.',
            'options' => [],
        ]), $this->topic);

        $this->assertSame('open_response', $attrs['type']);
        $this->assertNull($attrs['options']);
        $this->assertSame(['model_answer' => 'A reference answer about attention.'], $attrs['correct_answer']);
    }

    /**
     * Integration-audit Step 2: AI tags numeric items as coarse type "essay"
     * plus subtype "numeric" (AI/QB CORE_TYPE_MAP: numeric -> (essay,
     * numeric)). The mapper must read subtype and produce Laravel's
     * canonical NUMERIC shape ({ correct: <numeric string> }), not silently
     * collapse it into open_response.
     */
    public function test_essay_with_numeric_subtype_maps_to_numeric_type(): void
    {
        $attrs = $this->mapper->toAttributes($this->qb([
            'type' => 'essay',
            'subtype' => 'numeric',
            'answer' => '42',
            'options' => [],
        ]), $this->topic);

        $this->assertSame('numeric', $attrs['type']);
        $this->assertNull($attrs['options']);
        $this->assertSame(['correct' => '42'], $attrs['correct_answer']);
    }

    public function test_numeric_subtype_with_a_non_numeric_answer_is_rejected(): void
    {
        try {
            $this->mapper->toAttributes($this->qb([
                'type' => 'essay',
                'subtype' => 'numeric',
                'answer' => 'not-a-number',
                'options' => [],
            ]), $this->topic);
            $this->fail('Expected QuestionBankMappingException');
        } catch (QuestionBankMappingException $e) {
            $this->assertSame('unresolvable_answer', $e->reason);
        }
    }

    /**
     * Integration-audit Step 2: AI tags short-answer items as coarse type
     * "essay" plus subtype "short_answer" (AI/QB CORE_TYPE_MAP: short_answer
     * -> (essay, short_answer)). Must map to Laravel's canonical
     * SHORT_ANSWER type using the exact same { model_answer: ... } shape
     * manual authoring already uses for it.
     */
    public function test_essay_with_short_answer_subtype_maps_to_short_answer_type(): void
    {
        $attrs = $this->mapper->toAttributes($this->qb([
            'type' => 'essay',
            'subtype' => 'short_answer',
            'answer' => 'A hash map.',
            'options' => [],
        ]), $this->topic);

        $this->assertSame('short_answer', $attrs['type']);
        $this->assertNull($attrs['options']);
        $this->assertSame(['model_answer' => 'A hash map.'], $attrs['correct_answer']);
    }

    /**
     * Regression: essay with subtype=open_response (or no subtype at all)
     * must keep mapping to OPEN_RESPONSE exactly as before this fix.
     */
    public function test_essay_with_open_response_subtype_still_maps_to_open_response(): void
    {
        $attrs = $this->mapper->toAttributes($this->qb([
            'type' => 'essay',
            'subtype' => 'open_response',
            'answer' => 'A reference answer about attention.',
            'options' => [],
        ]), $this->topic);

        $this->assertSame('open_response', $attrs['type']);
        $this->assertSame(['model_answer' => 'A reference answer about attention.'], $attrs['correct_answer']);
    }

    public function test_empty_question_text_is_rejected(): void
    {
        try {
            $this->mapper->toAttributes($this->qb(['question_text' => '   ']), $this->topic);
            $this->fail('Expected QuestionBankMappingException');
        } catch (QuestionBankMappingException $e) {
            $this->assertSame('empty_question', $e->reason);
        }
    }

    public function test_import_is_idempotent_through_ai_question_id(): void
    {
        $payload = $this->qb(['id' => 'qb-stable-1']);

        foreach ([1, 2] as $_) {
            $attrs = $this->mapper->toAttributes($payload, $this->topic);
            Question::updateOrCreate(['ai_question_id' => $attrs['ai_question_id']], $attrs);
        }

        $this->assertSame(1, Question::query()->where('ai_question_id', 'qb-stable-1')->count());
        $stored = Question::query()->where('ai_question_id', 'qb-stable-1')->first();
        $this->assertSame('ai', $stored->source->value);
        $this->assertSame('in_review', $stored->status->value);
        $this->assertSame('medium', $stored->difficulty->value);
    }
}
