<?php

namespace Tests\Feature;

use App\Contracts\AI\AiGradingClientInterface;
use App\Enums\GradingStatus;
use App\Enums\RoleEnum;
use App\Jobs\RequestAiGradeProposal;
use App\Models\Assessment;
use App\Models\AssessmentForm;
use App\Models\AttemptAnswer;
use App\Models\GradeProposal;
use App\Models\Question;
use App\Models\Student;
use App\Models\Topic;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * AI-assisted grading integration: which question types dispatch
 * App\Jobs\RequestAiGradeProposal after the real submit pipeline
 * (AttemptSubmitted -> GradeSubmittedAttempt -> GradeAttempt), and the
 * job's own failure/discard behavior once it actually runs.
 */
class AiGradingEligibilityAndJobTest extends TestCase
{
    use \Illuminate\Foundation\Testing\RefreshDatabase;

    private function student(): User
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::STUDENT->value);
        Student::query()->create([
            'user_id' => $user->id,
            'external_id' => 'AI-ELIG-'.$user->id,
            'full_name' => 'AI Eligibility Student',
            'status' => 'active',
        ]);

        return $user;
    }

    /** @return array{0: Assessment, 1: string} assessment + the single form question's id */
    private function assessmentWithSingleQuestion(string $type, array $correctAnswer, float $points = 10.0, array $snapshotOverrides = []): array
    {
        $creator = User::factory()->create();
        $assessment = Assessment::query()->create([
            'created_by' => $creator->id,
            'title' => 'AI Eligibility Exam',
            'type' => 'course_exam',
            'status' => 'published',
            'is_graded' => true,
            'attempt_limit' => 1,
            'duration_minutes' => 30,
        ]);
        $topic = Topic::query()->create(['name' => 'AI Eligibility Topic '.uniqid(), 'is_active' => true]);
        $question = Question::query()->create([
            'created_by' => $creator->id,
            'topic_id' => $topic->id,
            'source' => 'human_authored',
            'status' => 'approved',
            'difficulty' => 'easy',
            'mark' => $points,
            'language' => 'en',
            'type' => $type,
            'content' => 'Eligibility question',
            'options' => in_array($type, ['single_choice', 'multiple_response'], true) ? ['A', 'B'] : null,
            'correct_answer' => $correctAnswer,
        ]);
        $form = AssessmentForm::query()->create([
            'assessment_id' => $assessment->id,
            'form_index' => 1,
            'version' => '1',
            'deterministic_seed' => 'ai-elig-'.uniqid(),
        ]);
        $formQuestion = $form->formQuestions()->create([
            'question_id' => $question->id,
            'position' => 1,
            'question_snapshot' => array_merge([
                'type' => $type,
                'content' => 'Eligibility question',
                'options' => in_array($type, ['single_choice', 'multiple_response'], true) ? ['A', 'B'] : [],
                'answer_key' => $correctAnswer,
                'marks' => $points,
            ], $snapshotOverrides),
            'points' => $points,
        ]);

        return [$assessment, $formQuestion->id];
    }

    private function submitSingleAnswer(User $user, Assessment $assessment, string $formQuestionId, $answer): void
    {
        Sanctum::actingAs($user, ['*']);
        $started = $this->postJson("/api/student/assessments/{$assessment->id}/attempts")->assertCreated();
        $attemptId = $started->json('data.id');

        $this->postJson("/api/student/attempts/{$attemptId}/answers", [
            'assessment_form_question_id' => $formQuestionId,
            'answer' => $answer,
        ])->assertOk();

        $this->postJson("/api/student/attempts/{$attemptId}/submit")->assertOk();
    }

    public function test_open_response_review_required_dispatches_an_ai_job(): void
    {
        Queue::fake();
        [$assessment, $formQuestionId] = $this->assessmentWithSingleQuestion('open_response', []);

        $this->submitSingleAnswer($this->student(), $assessment, $formQuestionId, 'My open response answer.');

        $answer = AttemptAnswer::query()->where('assessment_form_question_id', $formQuestionId)->firstOrFail();
        $this->assertSame(GradingStatus::REVIEW_REQUIRED, $answer->grading_status);
        Queue::assertPushed(RequestAiGradeProposal::class, fn ($job) => $job->attemptAnswerId === $answer->id);
    }

    public function test_short_answer_review_required_dispatches_an_ai_job(): void
    {
        Queue::fake();
        [$assessment, $formQuestionId] = $this->assessmentWithSingleQuestion('short_answer', ['Paris']);

        // Low similarity to the expected answer -> REVIEW_REQUIRED.
        $this->submitSingleAnswer($this->student(), $assessment, $formQuestionId, 'Completely unrelated text');

        $answer = AttemptAnswer::query()->where('assessment_form_question_id', $formQuestionId)->firstOrFail();
        $this->assertSame(GradingStatus::REVIEW_REQUIRED, $answer->grading_status);
        Queue::assertPushed(RequestAiGradeProposal::class, fn ($job) => $job->attemptAnswerId === $answer->id);
    }

    public function test_short_answer_auto_passed_by_similarity_does_not_dispatch_an_ai_job(): void
    {
        Queue::fake();
        [$assessment, $formQuestionId] = $this->assessmentWithSingleQuestion('short_answer', ['Paris']);

        $this->submitSingleAnswer($this->student(), $assessment, $formQuestionId, 'Paris');

        $answer = AttemptAnswer::query()->where('assessment_form_question_id', $formQuestionId)->firstOrFail();
        $this->assertNotSame(GradingStatus::REVIEW_REQUIRED, $answer->grading_status);
        Queue::assertNotPushed(RequestAiGradeProposal::class);
    }

    public function test_single_choice_does_not_dispatch_an_ai_job(): void
    {
        Queue::fake();
        [$assessment, $formQuestionId] = $this->assessmentWithSingleQuestion('single_choice', ['B']);

        $this->submitSingleAnswer($this->student(), $assessment, $formQuestionId, 'A');

        Queue::assertNotPushed(RequestAiGradeProposal::class);
    }

    public function test_multiple_response_does_not_dispatch_an_ai_job(): void
    {
        Queue::fake();
        [$assessment, $formQuestionId] = $this->assessmentWithSingleQuestion('multiple_response', ['A', 'B']);

        $this->submitSingleAnswer($this->student(), $assessment, $formQuestionId, ['A']);

        Queue::assertNotPushed(RequestAiGradeProposal::class);
    }

    public function test_true_false_does_not_dispatch_an_ai_job(): void
    {
        Queue::fake();
        [$assessment, $formQuestionId] = $this->assessmentWithSingleQuestion('true_false', ['true']);

        $this->submitSingleAnswer($this->student(), $assessment, $formQuestionId, 'false');

        Queue::assertNotPushed(RequestAiGradeProposal::class);
    }

    public function test_numeric_does_not_dispatch_an_ai_job(): void
    {
        Queue::fake();
        [$assessment, $formQuestionId] = $this->assessmentWithSingleQuestion('numeric', ['correct' => 42]);

        $this->submitSingleAnswer($this->student(), $assessment, $formQuestionId, '10');

        Queue::assertNotPushed(RequestAiGradeProposal::class);
    }

    public function test_code_review_required_dispatches_an_ai_job(): void
    {
        Queue::fake();
        // code_execution is disabled by default in this test environment
        // (see config/code_execution.php), so this question always resolves
        // to REVIEW_REQUIRED — confirming code answers in REVIEW_REQUIRED
        // now dispatch an AI grading proposal job just like open_response.
        [$assessment, $formQuestionId] = $this->assessmentWithSingleQuestion('code', [
            'coding_config' => [
                'language' => 'python',
                'test_cases' => [['input' => '', 'expected_output' => '1']],
            ],
        ]);

        $this->submitSingleAnswer($this->student(), $assessment, $formQuestionId, 'print(1)');

        $answer = AttemptAnswer::query()->where('assessment_form_question_id', $formQuestionId)->firstOrFail();
        $this->assertSame(GradingStatus::REVIEW_REQUIRED, $answer->grading_status);
        Queue::assertPushed(RequestAiGradeProposal::class, fn ($job) => $job->attemptAnswerId === $answer->id);
    }

    // --- Job-level behavior -------------------------------------------------

    public function test_job_discards_when_answer_already_resolved_before_it_runs(): void
    {
        [$assessment, $formQuestionId] = $this->assessmentWithSingleQuestion('open_response', []);
        $this->submitSingleAnswer($this->student(), $assessment, $formQuestionId, 'An answer.');
        $answer = AttemptAnswer::query()->where('assessment_form_question_id', $formQuestionId)->firstOrFail();

        // Simulate an instructor manually grading it before the queued job runs.
        $answer->update([
            'grading_status' => GradingStatus::MANUALLY_GRADED,
            'grading_source' => \App\Enums\GradingSource::MANUAL,
            'marks_awarded' => 4.0,
            'graded_at' => now(),
        ]);

        $stub = new class implements AiGradingClientInterface {
            public function proposeGrade(AttemptAnswer $answer): ?array
            {
                return ['proposed_marks' => 9.0, 'confidence' => null, 'justification' => 'Should never be used.', 'model_version' => null];
            }
        };
        $this->app->instance(AiGradingClientInterface::class, $stub);

        app(RequestAiGradeProposal::class, ['attemptAnswerId' => $answer->id])->handle(app(\App\Actions\Grading\CreateGradeProposal::class));

        $this->assertDatabaseCount('grade_proposals', 0);
        $this->assertSame('4.00', (string) $answer->fresh()->marks_awarded);
    }

    public function test_job_leaves_answer_review_required_when_ai_client_declines(): void
    {
        [$assessment, $formQuestionId] = $this->assessmentWithSingleQuestion('open_response', []);
        $this->submitSingleAnswer($this->student(), $assessment, $formQuestionId, 'An answer.');
        $answer = AttemptAnswer::query()->where('assessment_form_question_id', $formQuestionId)->firstOrFail();

        $stub = new class implements AiGradingClientInterface {
            public function proposeGrade(AttemptAnswer $answer): ?array
            {
                return null; // timeout / malformed / disabled — all collapse to null
            }
        };
        $this->app->instance(AiGradingClientInterface::class, $stub);

        app(RequestAiGradeProposal::class, ['attemptAnswerId' => $answer->id])->handle(app(\App\Actions\Grading\CreateGradeProposal::class));

        $this->assertDatabaseCount('grade_proposals', 0);
        $this->assertSame(GradingStatus::REVIEW_REQUIRED, $answer->fresh()->grading_status);
        // markForReview() already sets marks_awarded=0 (never null) during
        // the initial grading pass — a declined AI response must leave that
        // exactly as-is, not null it out or corrupt it in any way.
        $this->assertSame('0.00', (string) $answer->fresh()->marks_awarded);
    }

    public function test_job_is_a_no_op_for_a_deleted_answer(): void
    {
        app(RequestAiGradeProposal::class, ['attemptAnswerId' => (string) \Illuminate\Support\Str::uuid()])
            ->handle(app(\App\Actions\Grading\CreateGradeProposal::class));

        $this->assertDatabaseCount('grade_proposals', 0);
    }
}
