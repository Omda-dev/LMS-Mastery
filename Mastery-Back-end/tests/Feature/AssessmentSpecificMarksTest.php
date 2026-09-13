<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Models\Assessment;
use App\Models\AssessmentForm;
use App\Models\Attempt;
use App\Models\AttemptAnswer;
use App\Models\Question;
use App\Models\Student;
use App\Models\Topic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Marks-architecture audit: proves that `assessment_form_questions.points`
 * (+ its mirrored `question_snapshot.marks`) — NOT `questions.mark`/
 * `default_points` — is the authoritative, assessment-specific mark for a
 * question actually delivered in a form. This is pre-existing machinery
 * (DeterministicAssemblyService already writes `points` this way;
 * GradingService already reads `assessmentFormQuestion?->points` in
 * preference to any live Question value) — these tests exist because no
 * prior test explicitly proved the product requirement it enables: the same
 * Question Bank question can be worth different marks in different
 * assessments, and a question's own bank-wide default_points is never a
 * universal, immutable, cross-assessment score.
 *
 * DeterministicAssemblyService itself is not exercised or modified here —
 * these tests build the frozen AssessmentFormQuestion state directly
 * (identical fixture pattern to NumericToleranceGradingTest /
 * CodeQuestionGradingTest), which is the correct level to prove grading
 * reads the right authoritative value, independent of how a form was
 * assembled.
 */
class AssessmentSpecificMarksTest extends TestCase
{
    use RefreshDatabase;

    private ?Topic $topic = null;

    private function topic(): Topic
    {
        return $this->topic ??= Topic::query()->create(['name' => 'Marks Topic '.uniqid(), 'is_active' => true]);
    }

    private function student(): User
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::STUDENT->value);
        Student::query()->create([
            'user_id' => $user->id,
            'external_id' => 'MARKS-'.$user->id,
            'full_name' => 'Marks Student',
            'status' => 'active',
        ]);

        return $user;
    }

    /**
     * A single_choice question ("What is LLM?"-equivalent) with a bank-wide
     * default_points that is deliberately DIFFERENT from every per-assessment
     * `points` value used below, so a test failure that accidentally reads
     * the wrong column is immediately visible rather than passing by
     * coincidence.
     */
    private function singleChoiceQuestion(array $overrides = []): Question
    {
        $creator = User::factory()->create();

        return Question::query()->create(array_merge([
            'created_by' => $creator->id,
            'topic_id' => $this->topic()->id,
            'source' => 'human_authored',
            'status' => 'approved',
            'difficulty' => 'easy',
            'mark' => 99,
            'default_points' => 99,
            'language' => 'en',
            'type' => 'single_choice',
            'content' => 'What is LLM?',
            'options' => ['A', 'B'],
            'correct_answer' => ['correct' => 'A'],
        ], $overrides));
    }

    /** @return array{0: Assessment, 1: \App\Models\AssessmentFormQuestion} */
    private function assessmentWithFrozenForm(Question $question, float $points, string $title = 'Marks Exam'): array
    {
        $creator = User::factory()->create();
        $assessment = Assessment::query()->create([
            'created_by' => $creator->id,
            'title' => $title.' '.uniqid(),
            'type' => 'course_exam',
            'status' => 'published',
            'is_graded' => true,
            'attempt_limit' => 5,
            'duration_minutes' => 30,
        ]);
        $form = AssessmentForm::query()->create([
            'assessment_id' => $assessment->id,
            'form_index' => 1,
            'version' => '1',
            'deterministic_seed' => 'marks-'.uniqid(),
        ]);
        $formQuestion = $form->formQuestions()->create([
            'question_id' => $question->id,
            'position' => 1,
            // Matches DeterministicAssemblyService's own snapshot shape
            // exactly — this is the SAME frozen structure real assembly
            // produces, without invoking the protected service itself.
            'question_snapshot' => [
                'version_at' => $question->updated_at?->toISOString(),
                'content' => $question->content,
                'type' => $question->type->value,
                'options' => $question->options ?? [],
                'answer_key' => Question::normalizeAnswerKey($question->correct_answer),
                'marks' => $points,
            ],
            'points' => $points,
        ]);

        return [$assessment, $formQuestion];
    }

    /** @return array{score: float, marks_awarded: float} */
    private function attemptAndSubmit(Assessment $assessment, $formQuestion, string $answer): array
    {
        $user = $this->student();
        Sanctum::actingAs($user, ['*']);

        $attemptId = $this->postJson("/api/student/assessments/{$assessment->id}/attempts")
            ->assertCreated()->json('data.id');

        $this->postJson("/api/student/attempts/{$attemptId}/answers", [
            'assessment_form_question_id' => $formQuestion->id,
            'answer' => [$answer],
        ])->assertOk();

        $this->postJson("/api/student/attempts/{$attemptId}/submit")
            ->assertOk()->assertJsonPath('data.state', 'submitted');

        return [
            'score' => (float) Attempt::query()->findOrFail($attemptId)->score,
            'marks_awarded' => (float) AttemptAnswer::query()
                ->where('attempt_id', $attemptId)
                ->where('assessment_form_question_id', $formQuestion->id)
                ->value('marks_awarded'),
        ];
    }

    // ==================== A + B + C ====================

    /**
     * The exact product example: the SAME Question Bank row ("What is LLM?"
     * — one single, unduplicated question) is worth 1 mark in Assessment A
     * and 5 marks in Assessment B. Both attempts are graded independently
     * and correctly, entirely from each form's own frozen `points` — never
     * from the question's own `default_points` (99, deliberately never
     * matching either assigned mark).
     */
    public function test_the_same_qb_question_carries_independent_assigned_marks_in_two_different_assessments(): void
    {
        $question = $this->singleChoiceQuestion();

        [$assessmentA, $fqA] = $this->assessmentWithFrozenForm($question, 1, 'Assessment A (10 total)');
        [$assessmentB, $fqB] = $this->assessmentWithFrozenForm($question, 5, 'Assessment B (50 total)');

        $resultA = $this->attemptAndSubmit($assessmentA, $fqA, 'A');
        $resultB = $this->attemptAndSubmit($assessmentB, $fqB, 'A');

        $this->assertSame(1.0, $resultA['marks_awarded'], 'Assessment A must award exactly its own assigned mark.');
        $this->assertSame(5.0, $resultB['marks_awarded'], 'Assessment B must award exactly its own assigned mark.');
        $this->assertSame(1.0, $resultA['score']);
        $this->assertSame(5.0, $resultB['score']);

        // The question's own bank-wide default never changed and never
        // leaked into either result.
        $this->assertSame(99.0, (float) $question->fresh()->default_points);
    }

    /**
     * A wrong answer in the lower-stakes assessment and a correct answer in
     * the higher-stakes one — proves the two results are computed
     * completely independently, not just "both happen to show a number".
     */
    public function test_grading_one_assessments_attempt_never_affects_the_others_score(): void
    {
        $question = $this->singleChoiceQuestion();
        [$assessmentA, $fqA] = $this->assessmentWithFrozenForm($question, 1);
        [$assessmentB, $fqB] = $this->assessmentWithFrozenForm($question, 5);

        $resultA = $this->attemptAndSubmit($assessmentA, $fqA, 'B'); // wrong
        $resultB = $this->attemptAndSubmit($assessmentB, $fqB, 'A'); // correct

        $this->assertSame(0.0, $resultA['marks_awarded']);
        $this->assertSame(5.0, $resultB['marks_awarded']);
    }

    // ==================== D ====================

    /**
     * Once a form is assembled (frozen), later changing the Question Bank's
     * default/base mark must never retroactively alter that historical
     * form or any attempt against it.
     */
    public function test_changing_the_qb_default_mark_after_assembly_does_not_alter_the_historical_form(): void
    {
        $question = $this->singleChoiceQuestion(['default_points' => 2, 'mark' => 2]);
        [$assessment, $fq] = $this->assessmentWithFrozenForm($question, 2);

        // Instructor later edits the QB question's own default/base mark.
        $question->update(['default_points' => 10, 'mark' => 10]);

        $this->assertSame(2.0, (float) $fq->fresh()->points, 'The frozen form-question record must not change.');

        $result = $this->attemptAndSubmit($assessment, $fq->fresh(), 'A');

        $this->assertSame(2.0, $result['marks_awarded'], 'Grading must still use the mark that was assigned at assembly time, not the new default.');
    }

    // ==================== "authoritative source" regression ====================

    /**
     * Directly pins the authority order GradingService already implements:
     * the frozen assessment_form_questions.points wins over the live
     * Question's own mark, no matter how different the two are.
     */
    public function test_the_assessment_form_questions_points_column_is_authoritative_over_the_questions_own_mark(): void
    {
        $question = $this->singleChoiceQuestion(['default_points' => 100, 'mark' => 100]);
        [$assessment, $fq] = $this->assessmentWithFrozenForm($question, 3);

        $result = $this->attemptAndSubmit($assessment, $fq, 'A');

        $this->assertSame(3.0, $result['marks_awarded']);
    }

    // ==================== F ====================

    /**
     * A manually authored question and an AI-sourced question both use the
     * identical assessment-specific marks mechanism — same authority
     * (assessment_form_questions.points), same independence from their own
     * bank-wide default_points.
     */
    public function test_manual_and_ai_sourced_questions_both_use_independent_assessment_specific_marks(): void
    {
        $manual = $this->singleChoiceQuestion(['source' => 'human_authored', 'default_points' => 1, 'mark' => 1]);
        $ai = $this->singleChoiceQuestion(['source' => 'ai', 'default_points' => 1, 'mark' => 1, 'content' => 'AI: What is LLM?']);

        [$assessment, $fqManual] = $this->assessmentWithFrozenForm($manual, 4, 'Mixed-Source Exam');
        // Attach the AI question to the SAME assessment's form at a
        // different assigned mark, independent of its own default of 1.
        $form = $fqManual->form;
        $fqAi = $form->formQuestions()->create([
            'question_id' => $ai->id,
            'position' => 2,
            'question_snapshot' => [
                'version_at' => $ai->updated_at?->toISOString(),
                'content' => $ai->content,
                'type' => $ai->type->value,
                'options' => $ai->options ?? [],
                'answer_key' => Question::normalizeAnswerKey($ai->correct_answer),
                'marks' => 8,
            ],
            'points' => 8,
        ]);

        $user = $this->student();
        Sanctum::actingAs($user, ['*']);
        $attemptId = $this->postJson("/api/student/assessments/{$assessment->id}/attempts")->assertCreated()->json('data.id');
        $this->postJson("/api/student/attempts/{$attemptId}/answers", [
            'assessment_form_question_id' => $fqManual->id,
            'answer' => ['A'],
        ])->assertOk();
        $this->postJson("/api/student/attempts/{$attemptId}/answers", [
            'assessment_form_question_id' => $fqAi->id,
            'answer' => ['A'],
        ])->assertOk();
        $this->postJson("/api/student/attempts/{$attemptId}/submit")->assertOk();

        $manualAnswer = AttemptAnswer::query()->where('attempt_id', $attemptId)->where('assessment_form_question_id', $fqManual->id)->first();
        $aiAnswer = AttemptAnswer::query()->where('attempt_id', $attemptId)->where('assessment_form_question_id', $fqAi->id)->first();

        $this->assertSame(4.0, (float) $manualAnswer->marks_awarded);
        $this->assertSame(8.0, (float) $aiAnswer->marks_awarded);
        $this->assertSame(12.0, (float) Attempt::query()->find($attemptId)->score);
    }
}
