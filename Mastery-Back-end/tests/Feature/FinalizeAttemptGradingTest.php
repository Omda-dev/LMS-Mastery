<?php

namespace Tests\Feature;

use App\Actions\Grading\AcceptGradeProposal;
use App\Actions\Grading\AdjustGradeProposal;
use App\Actions\Grading\FinalizeAttemptGrading;
use App\Actions\Grading\RejectGradeProposal;
use App\Enums\GradeProposalStatus;
use App\Enums\GradingStatus;
use App\Enums\RoleEnum;
use App\Events\AttemptFullyGraded;
use App\Models\Assessment;
use App\Models\AssessmentForm;
use App\Models\Attempt;
use App\Models\AttemptAnswer;
use App\Models\GradeProposal;
use App\Models\Question;
use App\Models\Student;
use App\Models\Topic;
use App\Models\User;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * AI-assisted grading integration, audit Step 15 — TEST-FIRST regression
 * proof and fix. Before this integration, GradingService::finalizeAttempt()
 * (total score / graded_at / result_status / release / mastery pipeline)
 * was only ever reached from GradeAttempt::handle() — the initial
 * submit-time grading pass. Manual grading (GradingController::grade) and
 * Grade Proposal Accept/Adjust/Reject never re-ran ANY of that logic, so an
 * attempt whose LAST outstanding REVIEW_REQUIRED answer was resolved
 * through one of those paths stayed with score=null/graded_at=null forever
 * — confirmed by reading those call sites directly before this fix (see
 * FinalizeAttemptGrading's own docblock). These tests exercise the FIXED
 * behavior (App\Actions\Grading\FinalizeAttemptGrading, now called from
 * every one of those paths) and would fail against the pre-fix code, since
 * none of those call sites used to touch attempts.score/graded_at at all.
 */
class FinalizeAttemptGradingTest extends TestCase
{
    use \Illuminate\Foundation\Testing\RefreshDatabase;

    /** @return array{0: User, 1: Student} */
    private function student(): array
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::STUDENT->value);
        $student = Student::query()->create([
            'user_id' => $user->id,
            'external_id' => 'FINALIZE-'.$user->id,
            'full_name' => 'Finalize Student',
            'status' => 'active',
        ]);

        return [$user, $student];
    }

    private function instructor(): User
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value);

        return $user;
    }

    /**
     * One auto-gradable single_choice question (correct, 6 points) + one
     * open_response question (4 points, always REVIEW_REQUIRED) — exactly
     * the "5 auto + 2 review" shape from the approved brief, scaled down to
     * the minimum that still proves the fix (1 auto + 1 review is
     * sufficient: the review question is always the LAST one resolved).
     *
     * @return array{0: Assessment, 1: string, 2: string} assessment, auto form-question id, review form-question id
     */
    private function assessmentWithOneAutoAndOneReviewQuestion(string $releaseMode = 'manual'): array
    {
        $creator = User::factory()->create();
        $assessment = Assessment::query()->create([
            'created_by' => $creator->id,
            'title' => 'Finalize Exam',
            'type' => 'course_exam',
            'status' => 'published',
            'is_graded' => true,
            'attempt_limit' => 1,
            'duration_minutes' => 30,
            'result_release_mode' => $releaseMode,
        ]);
        $topic = Topic::query()->create(['name' => 'Finalize Topic '.uniqid(), 'is_active' => true]);

        $autoQuestion = Question::query()->create([
            'created_by' => $creator->id,
            'topic_id' => $topic->id,
            'source' => 'human_authored',
            'status' => 'approved',
            'difficulty' => 'easy',
            'mark' => 6,
            'language' => 'en',
            'type' => 'single_choice',
            'content' => 'Auto question',
            'options' => ['A', 'B'],
            'correct_answer' => ['B'],
        ]);
        $reviewQuestion = Question::query()->create([
            'created_by' => $creator->id,
            'topic_id' => $topic->id,
            'source' => 'human_authored',
            'status' => 'approved',
            'difficulty' => 'easy',
            'mark' => 4,
            'language' => 'en',
            'type' => 'open_response',
            'content' => 'Review question',
            'options' => null,
            'correct_answer' => null,
        ]);

        $form = AssessmentForm::query()->create([
            'assessment_id' => $assessment->id,
            'form_index' => 1,
            'version' => '1',
            'deterministic_seed' => 'finalize-'.uniqid(),
        ]);
        $autoFq = $form->formQuestions()->create([
            'question_id' => $autoQuestion->id,
            'position' => 1,
            'question_snapshot' => ['type' => 'single_choice', 'content' => 'Auto question', 'options' => ['A', 'B'], 'answer_key' => ['B'], 'marks' => 6],
            'points' => 6,
        ]);
        $reviewFq = $form->formQuestions()->create([
            'question_id' => $reviewQuestion->id,
            'position' => 2,
            'question_snapshot' => ['type' => 'open_response', 'content' => 'Review question', 'marks' => 4],
            'points' => 4,
        ]);

        return [$assessment, $autoFq->id, $reviewFq->id];
    }

    /** Starts, answers both questions correctly/reasonably, and submits — leaving exactly one REVIEW_REQUIRED answer. @return array{0: Attempt, 1: AttemptAnswer} attempt, review answer */
    private function submitLeavingOneReviewRequiredAnswer(User $user, Assessment $assessment, string $autoFqId, string $reviewFqId): array
    {
        Sanctum::actingAs($user, ['*']);
        $started = $this->postJson("/api/student/assessments/{$assessment->id}/attempts")->assertCreated();
        $attemptId = $started->json('data.id');

        $this->postJson("/api/student/attempts/{$attemptId}/answers", ['assessment_form_question_id' => $autoFqId, 'answer' => 'B'])->assertOk();
        $this->postJson("/api/student/attempts/{$attemptId}/answers", ['assessment_form_question_id' => $reviewFqId, 'answer' => 'My reasoned response.'])->assertOk();
        $this->postJson("/api/student/attempts/{$attemptId}/submit")->assertOk();

        $attempt = Attempt::query()->findOrFail($attemptId);
        $reviewAnswer = AttemptAnswer::query()->where('attempt_id', $attemptId)->where('assessment_form_question_id', $reviewFqId)->firstOrFail();

        return [$attempt, $reviewAnswer];
    }

    public function test_attempt_stays_ungraded_while_the_review_required_answer_is_outstanding(): void
    {
        [$assessment, $autoFqId, $reviewFqId] = $this->assessmentWithOneAutoAndOneReviewQuestion();
        [$user] = $this->student();

        [$attempt, $reviewAnswer] = $this->submitLeavingOneReviewRequiredAnswer($user, $assessment, $autoFqId, $reviewFqId);

        $attempt->refresh();
        $this->assertNull($attempt->score);
        $this->assertNull($attempt->graded_at);
        $this->assertNotSame('graded', $attempt->result_status);
        $this->assertSame(GradingStatus::REVIEW_REQUIRED, $reviewAnswer->fresh()->grading_status);
    }

    public function test_manual_grading_of_the_last_review_required_answer_finalizes_the_attempt(): void
    {
        Event::fake([AttemptFullyGraded::class]);
        [$assessment, $autoFqId, $reviewFqId] = $this->assessmentWithOneAutoAndOneReviewQuestion();
        [$user] = $this->student();
        [$attempt, $reviewAnswer] = $this->submitLeavingOneReviewRequiredAnswer($user, $assessment, $autoFqId, $reviewFqId);

        Sanctum::actingAs($this->instructor(), ['*']);
        $this->postJson("/api/instructor/attempt-answers/{$reviewAnswer->id}/grade", ['marks_awarded' => 3])->assertOk();

        $attempt->refresh();
        $this->assertSame('9.00', (string) $attempt->score); // 6 (auto) + 3 (manual)
        $this->assertNotNull($attempt->graded_at);
        $this->assertSame('graded', $attempt->result_status->value);
        $this->assertTrue($attempt->fresh()->selected_for_result);
        Event::assertDispatchedTimes(AttemptFullyGraded::class, 1);
        $this->assertDatabaseCount('mastery_evidences', 2);
    }

    public function test_proposal_accept_of_the_last_review_required_answer_finalizes_the_attempt(): void
    {
        Event::fake([AttemptFullyGraded::class]);
        [$assessment, $autoFqId, $reviewFqId] = $this->assessmentWithOneAutoAndOneReviewQuestion();
        [$user] = $this->student();
        [$attempt, $reviewAnswer] = $this->submitLeavingOneReviewRequiredAnswer($user, $assessment, $autoFqId, $reviewFqId);

        $proposal = GradeProposal::query()->create([
            'attempt_answer_id' => $reviewAnswer->id,
            'proposed_marks' => 4.0,
            'confidence' => null,
            'justification' => 'Fully correct.',
            'model_version' => null,
            'status' => GradeProposalStatus::PENDING,
        ]);

        app(AcceptGradeProposal::class)->handle($proposal, (string) $this->instructor()->id, 'Looks right');

        $attempt->refresh();
        $this->assertSame('10.00', (string) $attempt->score); // 6 + 4
        $this->assertNotNull($attempt->graded_at);
        $this->assertSame('graded', $attempt->result_status->value);
        Event::assertDispatchedTimes(AttemptFullyGraded::class, 1);
    }

    public function test_proposal_adjust_of_the_last_review_required_answer_finalizes_the_attempt(): void
    {
        Event::fake([AttemptFullyGraded::class]);
        [$assessment, $autoFqId, $reviewFqId] = $this->assessmentWithOneAutoAndOneReviewQuestion();
        [$user] = $this->student();
        [$attempt, $reviewAnswer] = $this->submitLeavingOneReviewRequiredAnswer($user, $assessment, $autoFqId, $reviewFqId);

        $proposal = GradeProposal::query()->create([
            'attempt_answer_id' => $reviewAnswer->id,
            'proposed_marks' => 4.0,
            'confidence' => null,
            'justification' => 'Mostly correct.',
            'model_version' => null,
            'status' => GradeProposalStatus::PENDING,
        ]);

        app(AdjustGradeProposal::class)->handle($proposal, 2.5, (string) $this->instructor()->id, 'Missed a key point');

        $attempt->refresh();
        $this->assertSame('8.50', (string) $attempt->score); // 6 + 2.5
        $this->assertNotNull($attempt->graded_at);
        $this->assertSame('graded', $attempt->result_status->value);
        Event::assertDispatchedTimes(AttemptFullyGraded::class, 1);
    }

    public function test_proposal_reject_with_manual_marks_of_the_last_review_required_answer_finalizes_the_attempt(): void
    {
        Event::fake([AttemptFullyGraded::class]);
        [$assessment, $autoFqId, $reviewFqId] = $this->assessmentWithOneAutoAndOneReviewQuestion();
        [$user] = $this->student();
        [$attempt, $reviewAnswer] = $this->submitLeavingOneReviewRequiredAnswer($user, $assessment, $autoFqId, $reviewFqId);

        $proposal = GradeProposal::query()->create([
            'attempt_answer_id' => $reviewAnswer->id,
            'proposed_marks' => 4.0,
            'confidence' => null,
            'justification' => 'Incorrectly generous.',
            'model_version' => null,
            'status' => GradeProposalStatus::PENDING,
        ]);

        app(RejectGradeProposal::class)->handle($proposal, (string) $this->instructor()->id, 'AI overstated correctness', 1.0);

        $attempt->refresh();
        $this->assertSame('7.00', (string) $attempt->score); // 6 + 1
        $this->assertNotNull($attempt->graded_at);
        $this->assertSame('graded', $attempt->result_status->value);
        Event::assertDispatchedTimes(AttemptFullyGraded::class, 1);
    }

    public function test_reject_without_manual_marks_does_not_finalize_the_attempt(): void
    {
        [$assessment, $autoFqId, $reviewFqId] = $this->assessmentWithOneAutoAndOneReviewQuestion();
        [$user] = $this->student();
        [$attempt, $reviewAnswer] = $this->submitLeavingOneReviewRequiredAnswer($user, $assessment, $autoFqId, $reviewFqId);

        $proposal = GradeProposal::query()->create([
            'attempt_answer_id' => $reviewAnswer->id,
            'proposed_marks' => 4.0,
            'confidence' => null,
            'justification' => 'Unclear.',
            'model_version' => null,
            'status' => GradeProposalStatus::PENDING,
        ]);

        app(RejectGradeProposal::class)->handle($proposal, (string) $this->instructor()->id, 'Send back for manual grading', null);

        $attempt->refresh();
        $this->assertNull($attempt->score);
        $this->assertNull($attempt->graded_at);
        $this->assertSame(GradingStatus::REVIEW_REQUIRED, $reviewAnswer->fresh()->grading_status);
    }

    public function test_immediate_release_mode_releases_the_attempt_once_it_is_finalized_after_delayed_resolution(): void
    {
        [$assessment, $autoFqId, $reviewFqId] = $this->assessmentWithOneAutoAndOneReviewQuestion('immediate');
        [$user] = $this->student();
        [$attempt, $reviewAnswer] = $this->submitLeavingOneReviewRequiredAnswer($user, $assessment, $autoFqId, $reviewFqId);

        // Not released while partially graded.
        $this->assertNull($attempt->fresh()->released_at);

        Sanctum::actingAs($this->instructor(), ['*']);
        $this->postJson("/api/instructor/attempt-answers/{$reviewAnswer->id}/grade", ['marks_awarded' => 4])->assertOk();

        $attempt->refresh();
        $this->assertNotNull($attempt->released_at);
        $this->assertDatabaseHas('assessment_result_releases', [
            'assessment_id' => $assessment->id,
            'attempt_id' => $attempt->id,
            'status' => 'released',
        ]);
    }

    public function test_finalize_reconciliation_is_idempotent_and_dispatches_fully_graded_exactly_once(): void
    {
        Event::fake([AttemptFullyGraded::class]);
        [$assessment, $autoFqId, $reviewFqId] = $this->assessmentWithOneAutoAndOneReviewQuestion();
        [$user] = $this->student();
        [$attempt, $reviewAnswer] = $this->submitLeavingOneReviewRequiredAnswer($user, $assessment, $autoFqId, $reviewFqId);

        Sanctum::actingAs($this->instructor(), ['*']);
        $this->postJson("/api/instructor/attempt-answers/{$reviewAnswer->id}/grade", ['marks_awarded' => 4])->assertOk();

        // Calling the reconciliation action again directly (as another
        // grading-decision call site legitimately might, e.g. a defensive
        // call after an unrelated correction) must be a pure no-op.
        app(FinalizeAttemptGrading::class)->handle($attempt->fresh());
        app(FinalizeAttemptGrading::class)->handle($attempt->fresh());

        Event::assertDispatchedTimes(AttemptFullyGraded::class, 1);
        $this->assertDatabaseCount('mastery_evidences', 2);
    }
}
