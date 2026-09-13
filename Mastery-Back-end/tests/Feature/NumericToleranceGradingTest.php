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
 * Integration-audit Step 11: per-question numeric tolerance, extending the
 * existing `correct_answer` JSON shape (`{correct, tolerance?, unit?}`) —
 * no schema change. Grading now compares
 * abs(student - correct) <= tolerance, defaulting to the original hardcoded
 * epsilon (0.0001) when no tolerance is configured, so every numeric
 * question authored before this phase keeps grading identically.
 */
class NumericToleranceGradingTest extends TestCase
{
    use RefreshDatabase;

    private function student(): User
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::STUDENT->value);
        Student::query()->create([
            'user_id' => $user->id,
            'external_id' => 'NUM-'.$user->id,
            'full_name' => 'Numeric Student',
            'status' => 'active',
        ]);

        return $user;
    }

    /** @return array{0: Assessment, 1: \Illuminate\Database\Eloquent\Model} */
    private function assessmentWithNumericQuestion(array $correctAnswer, int $marks = 4): array
    {
        $creator = User::factory()->create();
        $assessment = Assessment::query()->create([
            'created_by' => $creator->id,
            'title' => 'Numeric Tolerance Exam',
            'type' => 'course_exam',
            'status' => 'published',
            'is_graded' => true,
            'attempt_limit' => 5,
            'duration_minutes' => 30,
        ]);
        $topic = Topic::query()->create(['name' => 'Numeric Topic '.uniqid(), 'is_active' => true]);
        $question = Question::query()->create([
            'created_by' => $creator->id,
            'topic_id' => $topic->id,
            'source' => 'human_authored',
            'status' => 'approved',
            'difficulty' => 'easy',
            'mark' => $marks,
            'language' => 'en',
            'type' => 'numeric',
            'content' => 'What is the value?',
            'options' => null,
            'correct_answer' => $correctAnswer,
        ]);
        $form = AssessmentForm::query()->create([
            'assessment_id' => $assessment->id,
            'form_index' => 1,
            'version' => '1',
            'deterministic_seed' => 'numeric-'.uniqid(),
        ]);
        $formQuestion = $form->formQuestions()->create([
            'question_id' => $question->id,
            'position' => 1,
            'question_snapshot' => [
                // Matches DeterministicAssemblyService's own snapshot shape
                // exactly (including version_at) — this test's fixture
                // stands in for real assembly without invoking the
                // protected service itself.
                'version_at' => $question->updated_at?->toISOString(),
                'content' => $question->content,
                'type' => 'numeric',
                'options' => [],
                'answer_key' => Question::normalizeAnswerKey($question->correct_answer),
                'marks' => $marks,
            ],
            'points' => $marks,
        ]);

        return [$assessment, $formQuestion];
    }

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
            'score' => (float) \App\Models\Attempt::query()->findOrFail($attemptId)->score,
            'marks_awarded' => (float) \App\Models\AttemptAnswer::query()
                ->where('attempt_id', $attemptId)
                ->where('assessment_form_question_id', $formQuestion->id)
                ->value('marks_awarded'),
        ];
    }

    public function test_exact_match_is_always_full_marks(): void
    {
        [$assessment, $fq] = $this->assessmentWithNumericQuestion(['correct' => 42, 'tolerance' => 0.5], 4);
        $result = $this->attemptAndSubmit($assessment, $fq, '42');
        $this->assertSame(4.0, $result['marks_awarded']);
    }

    public function test_answer_inside_tolerance_is_full_marks(): void
    {
        [$assessment, $fq] = $this->assessmentWithNumericQuestion(['correct' => 42, 'tolerance' => 0.5], 4);
        $result = $this->attemptAndSubmit($assessment, $fq, '42.3');
        $this->assertSame(4.0, $result['marks_awarded']);
    }

    public function test_answer_exactly_at_the_tolerance_boundary_is_full_marks(): void
    {
        [$assessment, $fq] = $this->assessmentWithNumericQuestion(['correct' => 42, 'tolerance' => 0.5], 4);
        // abs(42.5 - 42) == 0.5 == tolerance -> inclusive boundary, full marks.
        $result = $this->attemptAndSubmit($assessment, $fq, '42.5');
        $this->assertSame(4.0, $result['marks_awarded']);
    }

    public function test_answer_outside_tolerance_is_zero_marks(): void
    {
        [$assessment, $fq] = $this->assessmentWithNumericQuestion(['correct' => 42, 'tolerance' => 0.5], 4);
        $result = $this->attemptAndSubmit($assessment, $fq, '42.51');
        $this->assertSame(0.0, $result['marks_awarded']);
    }

    public function test_zero_tolerance_requires_an_exact_match(): void
    {
        [$assessment, $fq] = $this->assessmentWithNumericQuestion(['correct' => 10, 'tolerance' => 0], 2);
        $exact = $this->attemptAndSubmit($assessment, $fq, '10');
        $this->assertSame(2.0, $exact['marks_awarded']);
    }

    public function test_zero_tolerance_rejects_a_near_miss(): void
    {
        [$assessment, $fq] = $this->assessmentWithNumericQuestion(['correct' => 10, 'tolerance' => 0], 2);
        $result = $this->attemptAndSubmit($assessment, $fq, '10.001');
        $this->assertSame(0.0, $result['marks_awarded']);
    }

    /**
     * Backwards compatibility: a numeric question authored before this
     * phase (no `tolerance` key at all — the exact shape every AI-imported
     * numeric question still has) keeps using the original hardcoded
     * epsilon, unaffected by tolerance existing as a feature.
     */
    public function test_legacy_question_without_tolerance_uses_the_default_epsilon(): void
    {
        [$assessment, $fq] = $this->assessmentWithNumericQuestion(['correct' => 7], 3);

        $exact = $this->attemptAndSubmit($assessment, $fq, '7');
        $this->assertSame(3.0, $exact['marks_awarded']);
    }

    public function test_legacy_question_without_tolerance_still_rejects_a_real_miss(): void
    {
        [$assessment, $fq] = $this->assessmentWithNumericQuestion(['correct' => 7], 3);
        $result = $this->attemptAndSubmit($assessment, $fq, '7.5');
        $this->assertSame(0.0, $result['marks_awarded']);
    }

    public function test_a_non_numeric_response_is_treated_as_zero_and_graded_not_crashed(): void
    {
        [$assessment, $fq] = $this->assessmentWithNumericQuestion(['correct' => 5, 'tolerance' => 0.1], 2);
        $result = $this->attemptAndSubmit($assessment, $fq, 'not-a-number');
        // (float) 'not-a-number' === 0.0 in PHP — a real miss, not a crash.
        $this->assertSame(0.0, $result['marks_awarded']);
    }

    // ---- request validation (StoreQuestionRequest / ValidatesQuestionAnswer) ----

    private function instructor(): array
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::INSTRUCTOR->value);
        $topic = Topic::query()->create(['name' => 'Numeric Authoring Topic', 'is_active' => true, 'kind' => 'topic', 'status' => 'active']);

        return [$user, $topic];
    }

    private function numericPayload(Topic $topic, array $answer): array
    {
        return [
            'text' => 'What is the mass in kg?',
            'type' => 'numeric',
            'topic_id' => $topic->id,
            'difficulty' => 'medium',
            'marks' => 2,
            'language' => 'en',
            'answer' => $answer,
        ];
    }

    public function test_a_positive_tolerance_is_accepted_and_persisted(): void
    {
        [$instructor, $topic] = $this->instructor();
        Sanctum::actingAs($instructor, ['*']);

        $response = $this->postJson('/api/questions', $this->numericPayload($topic, ['correct' => 42, 'tolerance' => 0.5, 'unit' => 'kg']))
            ->assertCreated();

        $question = Question::query()->findOrFail($response->json('data.id'));
        $this->assertSame(0.5, (float) $question->correct_answer['tolerance']);
        $this->assertSame('kg', $question->correct_answer['unit']);
    }

    public function test_a_negative_tolerance_is_rejected(): void
    {
        [$instructor, $topic] = $this->instructor();
        Sanctum::actingAs($instructor, ['*']);

        $this->postJson('/api/questions', $this->numericPayload($topic, ['correct' => 42, 'tolerance' => -1]))
            ->assertStatus(422)->assertJsonValidationErrors('answer');
    }

    public function test_an_overlong_unit_is_rejected(): void
    {
        [$instructor, $topic] = $this->instructor();
        Sanctum::actingAs($instructor, ['*']);

        $this->postJson('/api/questions', $this->numericPayload($topic, ['correct' => 42, 'unit' => str_repeat('x', 33)]))
            ->assertStatus(422)->assertJsonValidationErrors('answer');
    }

    public function test_tolerance_and_unit_remain_fully_optional(): void
    {
        [$instructor, $topic] = $this->instructor();
        Sanctum::actingAs($instructor, ['*']);

        $this->postJson('/api/questions', $this->numericPayload($topic, ['correct' => 42]))
            ->assertCreated();
    }

    // ==================== Validation pass follow-up: version drift ====================

    /**
     * Proves the exam-integrity requirement: a numeric question's tolerance
     * MUST be graded using the configuration that belonged to the delivered
     * (frozen) form — never a value edited into the live Question after the
     * form was already assembled and handed to the student.
     *
     * Sequence: assemble at T1 with tolerance=0.1 -> edit the live question
     * to tolerance=5 at T2 (question_snapshot.version_at no longer matches
     * the live Question.updated_at) -> student submits an answer 2 away from
     * correct. 2 is inside the NEW (live) tolerance of 5 but outside the
     * ORIGINAL (frozen) tolerance of 0.1. GradingService::numericTolerance()
     * must detect the version_at mismatch and refuse to trust the live
     * tolerance, falling back to the safe default epsilon (0.0001) instead
     * — so this answer must be marked wrong.
     *
     * Before the version-drift fix, GradingService trusted the live
     * Question.correct_answer unconditionally and this test failed (the
     * drifted tolerance of 5 wrongly accepted the answer).
     */
    public function test_grading_ignores_a_tolerance_edited_after_the_form_was_assembled(): void
    {
        \Illuminate\Support\Carbon::setTestNow('2026-09-01 10:00:00');
        [$assessment, $fq] = $this->assessmentWithNumericQuestion(['correct' => 10, 'tolerance' => 0.1], 4);

        // The snapshot's version_at was captured at assembly time, matching
        // the question's updated_at at that moment.
        $question = Question::query()->find($fq->question_id);
        $this->assertSame(
            $question->updated_at->toISOString(),
            $fq->question_snapshot['version_at'] ?? null,
        );

        // Edit the LIVE question a day later — tolerance drifts from 0.1 to 5.
        \Illuminate\Support\Carbon::setTestNow('2026-09-02 10:00:00');
        $question->update(['correct_answer' => ['correct' => 10, 'tolerance' => 5]]);
        $this->assertNotSame($question->fresh()->updated_at->toISOString(), $fq->question_snapshot['version_at']);

        // 12 is 2 away from 10: outside the frozen tolerance (0.1), inside the drifted one (5).
        $result = $this->attemptAndSubmit($assessment, $fq->fresh(), '12');
        \Illuminate\Support\Carbon::setTestNow();

        $this->assertSame(0.0, $result['marks_awarded'], 'A tolerance edited after assembly must never be trusted for a frozen form.');
    }

    /**
     * The inverse control: when the question has NOT been edited since
     * assembly (version_at still matches), the live tolerance is safe to
     * use and grading proceeds exactly as the other tests in this file
     * already prove.
     */
    public function test_grading_still_uses_the_live_tolerance_when_the_question_is_unchanged_since_assembly(): void
    {
        [$assessment, $fq] = $this->assessmentWithNumericQuestion(['correct' => 10, 'tolerance' => 3], 4);

        // 12 is 2 away from 10: inside tolerance 3, and the question was
        // never edited after assembly, so this is the trustworthy case.
        $result = $this->attemptAndSubmit($assessment, $fq, '12');

        $this->assertSame(4.0, $result['marks_awarded']);
    }
}
