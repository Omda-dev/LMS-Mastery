<?php

namespace Tests\Feature;

use App\Enums\AttemptState;
use App\Enums\GradeProposalStatus;
use App\Enums\GradingStatus;
use App\Enums\QuestionType;
use App\Enums\RoleEnum;
use App\Models\Assessment;
use App\Models\AssessmentForm;
use App\Models\AssessmentFormQuestion;
use App\Models\Attempt;
use App\Models\AttemptAnswer;
use App\Models\Course;
use App\Models\CrmGroup;
use App\Models\Diploma;
use App\Models\Enrolment;
use App\Models\GradeProposal;
use App\Models\InstructorScope;
use App\Models\Question;
use App\Models\QuestionVersion;
use App\Models\Student;
use App\Models\Topic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class InstructorStudentAttemptsTest extends TestCase
{
    use RefreshDatabase;

    public function test_authorized_instructor_can_retrieve_student_attempts_with_all_grading_details(): void
    {
        $instructor = $this->createInstructor();
        [$studentUser, $student] = $this->createStudent();
        $this->grantInstructorScope($instructor, $student);

        // Create assessment, question, attempt, and answer
        $assessment = Assessment::query()->create([
            'title' => 'Final Exam',
            'type' => 'course_exam',
            'status' => 'published',
            'time_limit' => 60,
            'duration_minutes' => 60,
            'passing_score' => 50,
            'created_by' => $instructor->id,
        ]);

        $topic = Topic::query()->create([
            'crm_external_id' => 'TOP-TEST-'.uniqid(),
            'name' => 'Algorithms',
            'is_active' => true,
        ]);

        $question = Question::query()->create([
            'topic_id' => $topic->id,
            'source' => 'human_authored',
            'status' => 'approved',
            'difficulty' => 'medium',
            'mark' => 10,
            'language' => 'en',
            'type' => QuestionType::OPEN_RESPONSE->value,
            'content' => 'Explain Dijkstra algorithm.',
            'ai_question_id' => 'ai-q-123',
        ]);

        $version = QuestionVersion::query()->create([
            'question_id' => $question->id,
            'version' => 1,
            'type' => QuestionType::OPEN_RESPONSE->value,
            'title' => 'Dijkstra Question',
            'prompt' => 'Explain Dijkstra algorithm in detail.',
            'configuration' => [
                'prompt' => 'Explain Dijkstra algorithm in detail.',
            ],
        ]);

        $form = AssessmentForm::query()->create([
            'assessment_id' => $assessment->id,
            'form_index' => 1,
            'version' => '1',
            'deterministic_seed' => 'seed-123',
        ]);

        $formQuestion = AssessmentFormQuestion::query()->create([
            'form_id' => $form->id,
            'question_id' => $question->id,
            'points' => 10,
            'position' => 1,
            'question_snapshot' => [
                'title' => 'Dijkstra Question',
                'prompt' => 'Explain Dijkstra algorithm in detail.',
                'marks' => 10,
                'type' => QuestionType::OPEN_RESPONSE->value,
            ],
        ]);

        $attempt = Attempt::query()->create([
            'assessment_id' => $assessment->id,
            'form_id' => $form->id,
            'student_id' => $student->id,
            'state' => AttemptState::SUBMITTED,
            'score' => 8.5,
            'started_at' => now()->subHour(),
            'submitted_at' => now()->subMinutes(10),
            'attempt_number' => 1,
            'item_order_snapshot' => [
                [
                    'assessment_form_question_id' => $formQuestion->id,
                    'points' => 10,
                    'prompt' => 'Explain Dijkstra algorithm in detail.',
                ],
            ],
        ]);

        $answer = AttemptAnswer::query()->create([
            'attempt_id' => $attempt->id,
            'assessment_form_question_id' => $formQuestion->id,
            'question_version_id' => $version->id,
            'answer' => 'It finds the shortest path using a priority queue.',
            'grading_status' => GradingStatus::REVIEW_REQUIRED,
            'marks_awarded' => 8.5,
            'feedback' => 'Good explanation.',
            'execution_result' => null,
        ]);

        $proposal = GradeProposal::query()->create([
            'attempt_answer_id' => $answer->id,
            'proposed_marks' => 8.5,
            'confidence' => 0.95,
            'justification' => 'Correct principles mentioned.',
            'model_version' => 'gemini-1.5-pro',
            'status' => GradeProposalStatus::PENDING,
        ]);

        Sanctum::actingAs($instructor, ['*']);

        $response = $this->getJson("/api/instructor/students/{$student->id}/attempts")
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.items.0.id', $attempt->id)
            ->assertJsonPath('data.items.0.assessment_id', $assessment->id)
            ->assertJsonPath('data.items.0.assessment.title', 'Final Exam')
            ->assertJsonPath('data.items.0.state', 'submitted')
            ->assertJsonPath('data.items.0.score', '8.50')
            ->assertJsonPath('data.items.0.total_marks', 10)
            ->assertJsonPath('data.items.0.percentage', 85)
            ->assertJsonPath('data.items.0.answers.0.id', $answer->id)
            ->assertJsonPath('data.items.0.answers.0.prompt', 'Explain Dijkstra algorithm in detail.')
            ->assertJsonPath('data.items.0.answers.0.answer', 'It finds the shortest path using a priority queue.')
            ->assertJsonPath('data.items.0.answers.0.grading_status', 'review_required')
            ->assertJsonPath('data.items.0.answers.0.max_mark', 10)
            ->assertJsonPath('data.items.0.answers.0.marks_awarded', '8.50')
            ->assertJsonPath('data.items.0.answers.0.feedback', 'Good explanation.')
            ->assertJsonPath('data.items.0.answers.0.pending_proposal.id', $proposal->id)
            ->assertJsonPath('data.items.0.answers.0.pending_proposal.proposed_marks', '8.50')
            ->assertJsonPath('data.items.0.answers.0.pending_proposal.why', 'Correct principles mentioned.');

        $this->assertNotEmpty($response->json('data.items.0.started_at'));
        $this->assertNotEmpty($response->json('data.items.0.submitted_at'));
    }

    public function test_instructor_cannot_retrieve_attempts_for_student_outside_their_scope(): void
    {
        $instructor = $this->createInstructor();
        [$outOfScopeUser, $outOfScopeStudent] = $this->createStudent();
        // Do NOT grant scope to $instructor for $outOfScopeStudent

        $assessment = Assessment::query()->create([
            'title' => 'Secret Exam',
            'type' => 'course_exam',
            'status' => 'published',
            'created_by' => $outOfScopeUser->id,
        ]);

        $form = AssessmentForm::query()->create([
            'assessment_id' => $assessment->id,
            'form_index' => 1,
            'version' => '1',
            'deterministic_seed' => 'seed-secret',
        ]);

        Attempt::query()->create([
            'assessment_id' => $assessment->id,
            'form_id' => $form->id,
            'student_id' => $outOfScopeStudent->id,
            'state' => AttemptState::SUBMITTED,
            'score' => 100,
            'started_at' => now(),
        ]);

        Sanctum::actingAs($instructor, ['*']);

        $response = $this->getJson("/api/instructor/students/{$outOfScopeStudent->id}/attempts")
            ->assertStatus(403);

        $this->assertStringNotContainsString('Secret Exam', $response->getContent());
    }

    public function test_authorized_instructor_receives_empty_collection_for_student_with_no_attempts(): void
    {
        $instructor = $this->createInstructor();
        [$studentUser, $student] = $this->createStudent();
        $this->grantInstructorScope($instructor, $student);

        Sanctum::actingAs($instructor, ['*']);

        $this->getJson("/api/instructor/students/{$student->id}/attempts")
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.items', []);
    }

    private function createStudent(): array
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::STUDENT->value);
        $student = Student::query()->create([
            'user_id' => $user->id,
            'external_id' => 'STD-'.$user->id,
            'full_name' => 'Student '.$user->id,
            'status' => 'active',
        ]);

        return [$user, $student];
    }

    private function createInstructor(): User
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::INSTRUCTOR->value);

        return $user;
    }

    private function grantInstructorScope(User $instructor, Student $student): void
    {
        $diploma = Diploma::query()->firstOrCreate(
            ['crm_external_id' => 'DIP-TEST-'.$instructor->id],
            ['name' => 'Test Diploma', 'is_active' => true]
        );
        $course = Course::query()->firstOrCreate(
            ['crm_external_id' => 'CRS-TEST-'.$instructor->id],
            ['diploma_id' => $diploma->id, 'name' => 'Test Course', 'is_active' => true]
        );
        $crmGroup = CrmGroup::query()->firstOrCreate(
            ['crm_external_id' => 'GRP-TEST-'.$instructor->id],
            ['course_id' => $course->id, 'name' => 'Test Group', 'is_active' => true]
        );
        Enrolment::query()->firstOrCreate(
            ['student_id' => $student->id, 'crm_group_id' => $crmGroup->id],
            ['crm_external_id' => 'ENR-TEST-'.$student->id, 'status' => 'enrolled']
        );
        InstructorScope::query()->firstOrCreate(
            ['instructor_id' => $instructor->id, 'course_id' => $course->id, 'crm_group_id' => $crmGroup->id]
        );
    }
}
