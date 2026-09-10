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

    public function test_coding_questions_are_excluded_in_v1(): void
    {
        $this->assertFalse($this->mapper->supports($this->qb(['type' => 'coding'])));

        try {
            $this->mapper->toAttributes($this->qb(['type' => 'coding', 'answer' => 'def f(): ...']), $this->topic);
            $this->fail('Expected QuestionBankMappingException');
        } catch (QuestionBankMappingException $e) {
            $this->assertSame('unsupported_type', $e->reason);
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
