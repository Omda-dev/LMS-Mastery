<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Models\Assessment;
use App\Models\AssessmentForm;
use App\Models\Question;
use App\Models\Student;
use App\Models\Topic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Code V2, Phase 13 B: what a student actually receives when starting an
 * attempt containing a CODE question — starter_code/language/visible tests
 * ARE delivered (a genuine UX gap before this phase: neither the frozen
 * question_snapshot nor the live question was ever read for these fields),
 * while rubric/reference_solution/hidden tests are NEVER delivered, exactly
 * like every other question type's answer-key fields.
 */
class CodeQuestionDeliveryTest extends TestCase
{
    use RefreshDatabase;

    private function student(): User
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::STUDENT->value);
        Student::query()->create([
            'user_id' => $user->id,
            'external_id' => 'CODEDEL-'.$user->id,
            'full_name' => 'Code Delivery Student',
            'status' => 'active',
        ]);

        return $user;
    }

    private function assembledCodeAssessment(array $correctAnswer): array
    {
        $creator = User::factory()->create();
        $assessment = Assessment::query()->create([
            'created_by' => $creator->id,
            'title' => 'Code Delivery Exam',
            'type' => 'course_exam',
            'status' => 'published',
            'is_graded' => true,
            'attempt_limit' => 5,
            'duration_minutes' => 30,
        ]);
        $topic = Topic::query()->create(['name' => 'Code Delivery Topic '.uniqid(), 'is_active' => true]);
        $question = Question::query()->create([
            'created_by' => $creator->id,
            'topic_id' => $topic->id,
            'source' => 'human_authored',
            'status' => 'approved',
            'difficulty' => 'medium',
            'mark' => 10,
            'language' => 'en',
            'type' => 'code',
            'content' => 'Write a function that sums two numbers.',
            'options' => null,
            'correct_answer' => $correctAnswer,
        ]);
        $form = AssessmentForm::query()->create([
            'assessment_id' => $assessment->id,
            'form_index' => 1,
            'version' => '1',
            'deterministic_seed' => 'code-delivery-'.uniqid(),
        ]);
        $formQuestion = $form->formQuestions()->create([
            'question_id' => $question->id,
            'position' => 1,
            'question_snapshot' => [
                'version_at' => $question->updated_at?->toISOString(),
                'content' => $question->content,
                'type' => 'code',
                'options' => [],
                'answer_key' => Question::normalizeAnswerKey($question->correct_answer),
                'marks' => 10,
            ],
            'points' => 10,
        ]);

        return [$assessment, $question, $formQuestion];
    }

    public function test_starter_code_language_and_visible_tests_are_delivered_at_attempt_start(): void
    {
        [$assessment] = $this->assembledCodeAssessment([
            'starter_code' => 'def add(a, b):\n    pass\n',
            'rubric' => 'Secret grading rubric, never delivered',
            'reference_solution' => 'def add(a, b): return a + b',
            'coding_config' => [
                'language' => 'python',
                'visible_tests' => [['input' => '1 2', 'expected_output' => '3']],
                'hidden_tests' => [['input' => '5 5', 'expected_output' => '10']],
            ],
        ]);
        Sanctum::actingAs($this->student(), ['*']);

        $body = $this->postJson("/api/student/assessments/{$assessment->id}/attempts")->assertCreated()->json();
        $item = $body['data']['items'][0];

        $this->assertSame('python', $item['language']);
        $this->assertSame('def add(a, b):\n    pass\n', $item['starter_code']);
        $this->assertSame([['input' => '1 2', 'expected_output' => '3']], $item['visible_tests']);
    }

    public function test_rubric_reference_solution_and_hidden_tests_are_never_delivered(): void
    {
        [$assessment] = $this->assembledCodeAssessment([
            'starter_code' => 'def add(a, b):\n    pass\n',
            'rubric' => 'Secret grading rubric, never delivered',
            'reference_solution' => 'def add(a, b): return a + b',
            'coding_config' => [
                'language' => 'python',
                'visible_tests' => [['input' => '1 2', 'expected_output' => '3']],
                'hidden_tests' => [['input' => '5 5', 'expected_output' => '10']],
            ],
        ]);
        Sanctum::actingAs($this->student(), ['*']);

        $body = $this->postJson("/api/student/assessments/{$assessment->id}/attempts")->assertCreated()->json();
        $raw = json_encode($body);

        $this->assertStringNotContainsString('Secret grading rubric', $raw);
        $this->assertStringNotContainsString('return a + b', $raw);
        $this->assertStringNotContainsString('"5 5"', $raw);
        $this->assertStringNotContainsString('expected_output":"10"', $raw);
    }

    /**
     * Backwards compatibility: every code question authored before Code V2
     * (manual authoring only ever wrote `{starter_code, rubric}` — no
     * coding_config at all) still delivers its starter_code, with an empty
     * language and no visible tests, exactly as it would have with nothing
     * new added.
     */
    public function test_a_pre_code_v2_question_with_no_coding_config_still_delivers_starter_code(): void
    {
        [$assessment] = $this->assembledCodeAssessment([
            'starter_code' => 'function add(a, b) { }',
            'rubric' => 'Grade manually.',
        ]);
        Sanctum::actingAs($this->student(), ['*']);

        $body = $this->postJson("/api/student/assessments/{$assessment->id}/attempts")->assertCreated()->json();
        $item = $body['data']['items'][0];

        $this->assertSame('function add(a, b) { }', $item['starter_code']);
        $this->assertNull($item['language']);
        $this->assertSame([], $item['visible_tests']);
    }

    /**
     * Version safety for DISPLAY, mirroring the grading-time guard: if the
     * live question is edited after the form was assembled, starter_code/
     * visible_tests must not silently show the NEW configuration to a
     * student who has not yet started (or is resuming) — they get an empty,
     * safe placeholder instead, consistent with grading's own refusal to
     * trust a drifted live config.
     */
    public function test_starter_code_is_withheld_if_the_question_was_edited_after_assembly(): void
    {
        \Illuminate\Support\Carbon::setTestNow('2026-09-01 10:00:00');
        [$assessment, $question] = $this->assembledCodeAssessment([
            'starter_code' => 'def add(a, b):\n    pass\n',
            'rubric' => 'Original',
            'coding_config' => ['language' => 'python', 'visible_tests' => [['input' => '', 'expected_output' => '3']]],
        ]);

        \Illuminate\Support\Carbon::setTestNow('2026-09-02 10:00:00');
        $question->update(['correct_answer' => [
            'starter_code' => 'def add(a, b): return "edited"',
            'rubric' => 'Edited',
            'coding_config' => ['language' => 'python', 'visible_tests' => [['input' => '', 'expected_output' => 'edited']]],
        ]]);

        Sanctum::actingAs($this->student(), ['*']);
        $body = $this->postJson("/api/student/assessments/{$assessment->id}/attempts")->assertCreated()->json();
        \Illuminate\Support\Carbon::setTestNow();

        $item = $body['data']['items'][0];
        $this->assertSame('', $item['starter_code']);
        $this->assertSame([], $item['visible_tests']);
    }
}
