<?php

namespace Tests\Feature;

use App\Actions\Grading\AdjustGradeProposal;
use App\Actions\Grading\RejectGradeProposal;
use App\Enums\GradeProposalStatus;
use App\Enums\GradingStatus;
use App\Enums\RoleEnum;
use App\Models\Assessment;
use App\Models\AssessmentForm;
use App\Models\Attempt;
use App\Models\AttemptAnswer;
use App\Models\GradeProposal;
use App\Models\Question;
use App\Models\Student;
use App\Models\Topic;
use App\Models\User;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Audit Step 14: assessment_form_questions.points is the authoritative
 * maximum mark everywhere an instructor (or an instructor acting on an AI
 * proposal) supplies a mark — the flat manual-grading path previously
 * enforced no upper bound at all (only `min:0` at the FormRequest level).
 */
class GradeProposalMaxMarkBoundsTest extends TestCase
{
    use \Illuminate\Foundation\Testing\RefreshDatabase;

    private function instructor(): User
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value);

        return $user;
    }

    /** @return array{0: Attempt, 1: AttemptAnswer} */
    private function reviewRequiredAnswer(float $points = 10.0): array
    {
        $creator = User::factory()->create();
        $studentUser = User::factory()->create();
        $studentUser->assignRole(RoleEnum::STUDENT->value);
        $student = Student::query()->create([
            'user_id' => $studentUser->id,
            'external_id' => 'BOUNDS-'.$studentUser->id,
            'full_name' => 'Bounds Student',
            'status' => 'active',
        ]);

        $assessment = Assessment::query()->create([
            'created_by' => $creator->id,
            'title' => 'Bounds Exam',
            'type' => 'course_exam',
            'status' => 'published',
            'is_graded' => true,
            'attempt_limit' => 1,
            'duration_minutes' => 30,
        ]);
        $topic = Topic::query()->create(['name' => 'Bounds Topic '.uniqid(), 'is_active' => true]);
        $question = Question::query()->create([
            'created_by' => $creator->id,
            'topic_id' => $topic->id,
            'source' => 'human_authored',
            'status' => 'approved',
            'difficulty' => 'easy',
            'mark' => 999, // deliberately different from the form-specific points below
            'language' => 'en',
            'type' => 'open_response',
            'content' => 'Bounds question',
            'options' => null,
            'correct_answer' => null,
        ]);
        $form = AssessmentForm::query()->create([
            'assessment_id' => $assessment->id,
            'form_index' => 1,
            'version' => '1',
            'deterministic_seed' => 'bounds-'.uniqid(),
        ]);
        $formQuestion = $form->formQuestions()->create([
            'question_id' => $question->id,
            'position' => 1,
            'question_snapshot' => ['type' => 'open_response', 'content' => 'Bounds question', 'marks' => $points],
            'points' => $points,
        ]);

        $attempt = Attempt::query()->create([
            'assessment_id' => $assessment->id,
            'form_id' => $form->id,
            'assessment_form_id' => $form->id,
            'student_id' => $student->id,
            'attempt_number' => 1,
            'state' => 'submitted',
            'started_at' => now()->subMinutes(5),
            'submitted_at' => now(),
        ]);
        $answer = AttemptAnswer::query()->create([
            'attempt_id' => $attempt->id,
            'assessment_form_question_id' => $formQuestion->id,
            'answer' => ['A response.'],
            'grading_status' => GradingStatus::REVIEW_REQUIRED,
        ]);

        return [$attempt, $answer];
    }

    public function test_manual_grade_endpoint_rejects_marks_above_form_specific_points(): void
    {
        [$attempt, $answer] = $this->reviewRequiredAnswer(points: 10.0);

        Sanctum::actingAs($this->instructor(), ['*']);

        $this->postJson("/api/instructor/attempt-answers/{$answer->id}/grade", ['marks_awarded' => 15])
            ->assertStatus(422);

        $this->assertSame(GradingStatus::REVIEW_REQUIRED, $answer->fresh()->grading_status);
    }

    public function test_manual_grade_endpoint_accepts_marks_within_bounds(): void
    {
        [$attempt, $answer] = $this->reviewRequiredAnswer(points: 10.0);

        Sanctum::actingAs($this->instructor(), ['*']);

        $this->postJson("/api/instructor/attempt-answers/{$answer->id}/grade", ['marks_awarded' => 10])
            ->assertOk();

        $this->assertSame('10.00', (string) $answer->fresh()->marks_awarded);
    }

    public function test_adjust_grade_proposal_rejects_final_marks_above_form_specific_points(): void
    {
        [$attempt, $answer] = $this->reviewRequiredAnswer(points: 8.0);
        $proposal = GradeProposal::query()->create([
            'attempt_answer_id' => $answer->id,
            'proposed_marks' => 5.0,
            'confidence' => null,
            'justification' => 'Reasonable.',
            'model_version' => null,
            'status' => GradeProposalStatus::PENDING,
        ]);

        $this->expectException(ValidationException::class);

        app(AdjustGradeProposal::class)->handle($proposal, 12.0, (string) $this->instructor()->id, 'Too generous adjustment attempt');
    }

    public function test_reject_grade_proposal_rejects_manual_marks_above_form_specific_points(): void
    {
        [$attempt, $answer] = $this->reviewRequiredAnswer(points: 8.0);
        $proposal = GradeProposal::query()->create([
            'attempt_answer_id' => $answer->id,
            'proposed_marks' => 5.0,
            'confidence' => null,
            'justification' => 'Reasonable.',
            'model_version' => null,
            'status' => GradeProposalStatus::PENDING,
        ]);

        $this->expectException(ValidationException::class);

        app(RejectGradeProposal::class)->handle($proposal, (string) $this->instructor()->id, 'Manual override too high', 20.0);
    }
}
