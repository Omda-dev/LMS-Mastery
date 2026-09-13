<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Models\Question;
use App\Models\Topic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Integration-audit Step 5: the practice-question list must never expose the
 * correct answer/option index before the student attempts the question — the
 * correct index is only ever returned by the per-question reveal() route,
 * which PracticePlayer.jsx's existing "Save & check" action now calls after
 * the student has already chosen an answer.
 */
class PracticeQuestionSecurityTest extends TestCase
{
    use RefreshDatabase;

    private function student(): User
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::STUDENT->value);

        return $user;
    }

    private function practiceQuestion(array $overrides = []): Question
    {
        $topic = Topic::query()->create(['name' => 'Practice Topic '.uniqid(), 'is_active' => true]);

        return Question::query()->create(array_merge([
            'topic_id' => $topic->id,
            'source' => 'human',
            'status' => 'approved',
            'difficulty' => 'easy',
            'mark' => 1,
            'language' => 'en',
            'type' => 'single_choice',
            'content' => 'What is the capital of France?',
            'options' => ['Paris', 'London', 'Rome'],
            'correct_answer' => ['correct' => 'Paris'],
        ], $overrides));
    }

    public function test_practice_list_never_exposes_the_correct_answer(): void
    {
        $this->practiceQuestion();
        Sanctum::actingAs($this->student(), ['*']);

        $response = $this->getJson('/api/student/practice/questions')->assertOk();

        $items = $response->json('data');
        $this->assertNotEmpty($items);
        foreach ($items as $item) {
            $this->assertArrayNotHasKey('answer', $item);
            $this->assertArrayNotHasKey('correct_answer', $item);
            $this->assertArrayNotHasKey('answer_key', $item);
            // The page still renders from this response: question text and
            // options are still present.
            $this->assertArrayHasKey('question', $item);
            $this->assertArrayHasKey('options', $item);
            $this->assertNotEmpty($item['options']);
        }
    }

    public function test_reveal_returns_the_correct_option_index_only_for_an_eligible_question(): void
    {
        $question = $this->practiceQuestion(['options' => ['Paris', 'London', 'Rome'], 'correct_answer' => ['correct' => 'London']]);
        Sanctum::actingAs($this->student(), ['*']);

        $this->getJson("/api/student/practice/questions/{$question->id}/reveal")
            ->assertOk()
            ->assertJsonPath('data.id', $question->id)
            ->assertJsonPath('data.answer', 1);
    }

    public function test_reveal_404s_for_a_question_never_offered_for_practice(): void
    {
        $draftHuman = $this->practiceQuestion(['status' => 'draft', 'source' => 'human']);
        Sanctum::actingAs($this->student(), ['*']);

        $this->getJson("/api/student/practice-questions/{$draftHuman->id}/reveal")->assertNotFound();
    }
}
