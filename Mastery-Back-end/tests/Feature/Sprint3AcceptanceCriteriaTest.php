<?php

namespace Tests\Feature;

use App\Actions\Grading\AcceptGradeProposal;
use App\Actions\Grading\AdjustGradeProposal;
use App\Actions\Grading\GradeWithRubric;
use App\Actions\Grading\RejectGradeProposal;
use App\Actions\Groups\CreateSmartGroup;
use App\Actions\Groups\EvaluateSmartGroup;
use App\Actions\Groups\PreviewSmartGroup;
use App\Enums\GradeProposalStatus;
use App\Enums\RoleEnum;
use App\Enums\SmartGroupLogicalOperatorEnum;
use App\Models\Assessment;
use App\Models\AssessmentForm;
use App\Models\AssessmentResultRelease;
use App\Models\Attempt;
use App\Models\AttemptAnswer;
use App\Models\Course;
use App\Models\CrmGroup;
use App\Models\Diploma;
use App\Models\Enrolment;
use App\Models\FormItem;
use App\Models\GradeProposal;
use App\Models\InstructorScope;
use App\Models\MasteryEvidence;
use App\Models\MasteryGroup;
use App\Models\MasteryScore;
use App\Models\Question;
use App\Models\QuestionVersion;
use App\Models\Rubric;
use App\Models\RubricCriterion;
use App\Models\Student;
use App\Models\Topic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class Sprint3AcceptanceCriteriaTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    private function createStudentWithUser(): array
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::STUDENT->value);
        $student = Student::query()->create([
            'user_id' => $user->id,
            'external_id' => 'STD-' . $user->id,
            'full_name' => 'Test Student ' . $user->id,
            'status' => 'active',
        ]);

        return [$user, $student];
    }

    private function createInstructorUser(): User
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::INSTRUCTOR->value);

        return $user;
    }

    private function createAdminUser(): User
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value);

        return $user;
    }

    private function createAttemptAnswer(Student $student, array $answer = ['Sample answer']): AttemptAnswer
    {
        $assessment = Assessment::query()->create([
            'created_by' => $student->user_id,
            'title' => 'Biology Exam',
            'type' => 'graded',
            'status' => 'published',
            'is_graded' => true,
        ]);

        $form = AssessmentForm::query()->create([
            'assessment_id' => $assessment->id,
            'form_index' => 1,
            'version' => '1',
            'deterministic_seed' => 'seed-abc',
        ]);

        $topic = Topic::query()->create([
            'crm_external_id' => 'TOP-BIO',
            'name' => 'Cell Biology',
            'is_active' => true,
        ]);

        $question = Question::query()->create([
            'topic_id' => $topic->id,
            'source' => 'human_authored',
            'status' => 'approved',
            'difficulty' => 'medium',
            'mark' => 20,
            'language' => 'en',
        ]);

        $version = QuestionVersion::query()->create([
            'question_id' => $question->id,
            'version' => 1,
            'type' => 'short_answer',
            'answer_key' => ['Mitochondria is the powerhouse of the cell'],
            'configuration' => [],
        ]);

        $formItem = FormItem::query()->create([
            'form_id' => $form->id,
            'question_version_id' => $version->id,
            'position' => 1,
            'option_order_seed' => 'seed-abc',
        ]);

        $attempt = Attempt::query()->create([
            'assessment_id' => $assessment->id,
            'form_id' => $form->id,
            'student_id' => $student->id,
            'started_at' => now()->subMinutes(30),
            'state' => 'submitted',
            'submitted_at' => now(),
        ]);

        return AttemptAnswer::query()->create([
            'attempt_id' => $attempt->id,
            'form_item_id' => $formItem->id,
            'question_version_id' => $version->id,
            'answer' => $answer,
            'grading_status' => 'review_required',
        ]);
    }

    public function test_accept_grade_proposal_flow(): void
    {
        [$studentUser, $student] = $this->createStudentWithUser();
        $instructor = $this->createInstructorUser();
        $answer = $this->createAttemptAnswer($student);

        $proposal = GradeProposal::query()->create([
            'attempt_answer_id' => $answer->id,
            'model_version' => 'mock-ai-v1',
            'proposed_marks' => 18.00,
            'confidence' => 0.95,
            'justification' => 'Strong response matching expected concepts.',
            'status' => GradeProposalStatus::PENDING,
        ]);

        $updated = app(AcceptGradeProposal::class)->handle($proposal, $instructor->id, 'Good justification');

        $this->assertSame(GradeProposalStatus::ACCEPTED, $updated->status);
        $this->assertDatabaseHas('grade_proposal_decisions', [
            'proposal_id' => $proposal->id,
            'decision' => 'accepted',
            'final_marks' => '18.00',
            'decided_by' => $instructor->id,
        ]);
        $this->assertDatabaseHas('attempt_answers', [
            'id' => $answer->id,
            'marks_awarded' => '18.00',
            'grading_status' => 'manually_graded',
            'grading_source' => 'ai_proposed_human_accepted',
            'graded_by' => $instructor->id,
        ]);
    }

    public function test_adjust_grade_proposal_flow(): void
    {
        [$studentUser, $student] = $this->createStudentWithUser();
        $instructor = $this->createInstructorUser();
        $answer = $this->createAttemptAnswer($student);

        $proposal = GradeProposal::query()->create([
            'attempt_answer_id' => $answer->id,
            'model_version' => 'mock-ai-v1',
            'proposed_marks' => 15.00,
            'confidence' => 0.85,
            'justification' => 'Partial credit.',
            'status' => GradeProposalStatus::PENDING,
        ]);

        $updated = app(AdjustGradeProposal::class)->handle($proposal, 17.50, $instructor->id, 'Extra point for detail');

        $this->assertSame(GradeProposalStatus::ADJUSTED, $updated->status);
        $this->assertDatabaseHas('grade_proposal_decisions', [
            'proposal_id' => $proposal->id,
            'decision' => 'adjusted',
            'final_marks' => '17.50',
            'adjustment' => '2.50',
            'reason' => 'Extra point for detail',
            'decided_by' => $instructor->id,
        ]);
        $this->assertDatabaseHas('attempt_answers', [
            'id' => $answer->id,
            'marks_awarded' => '17.50',
            'grading_status' => 'manually_graded',
            'grading_source' => 'human_adjusted',
            'feedback' => 'Extra point for detail',
        ]);
    }

    public function test_reject_grade_proposal_flow(): void
    {
        [$studentUser, $student] = $this->createStudentWithUser();
        $instructor = $this->createInstructorUser();
        $answer = $this->createAttemptAnswer($student);

        $proposal = GradeProposal::query()->create([
            'attempt_answer_id' => $answer->id,
            'model_version' => 'mock-ai-v1',
            'proposed_marks' => 14.00,
            'confidence' => 0.82,
            'justification' => 'Proposed score',
            'status' => GradeProposalStatus::PENDING,
        ]);

        $updated = app(RejectGradeProposal::class)->handle($proposal, $instructor->id, 'Incorrect reasoning', 5.00);

        $this->assertSame(GradeProposalStatus::REJECTED, $updated->status);
        $this->assertDatabaseHas('grade_proposal_decisions', [
            'proposal_id' => $proposal->id,
            'decision' => 'rejected',
            'final_marks' => '5.00',
            'reason' => 'Incorrect reasoning',
            'decided_by' => $instructor->id,
        ]);
        $this->assertDatabaseHas('attempt_answers', [
            'id' => $answer->id,
            'marks_awarded' => '5.00',
            'grading_status' => 'manually_graded',
            'grading_source' => 'manual',
        ]);
    }

    public function test_grade_proposal_api_endpoints(): void
    {
        [$studentUser, $student] = $this->createStudentWithUser();
        $instructor = $this->createInstructorUser();
        $answer = $this->createAttemptAnswer($student);

        $proposal = GradeProposal::query()->create([
            'attempt_answer_id' => $answer->id,
            'model_version' => 'mock-ai-v1',
            'proposed_marks' => 12.00,
            'confidence' => 0.90,
            'justification' => 'Good attempt.',
            'status' => GradeProposalStatus::PENDING,
        ]);

        Sanctum::actingAs($instructor, ['*']);
        $this->grantInstructorScope($instructor, $student);

        // List pending proposals
        $this->getJson('/api/instructor/grade-proposals')
            ->assertOk()
            ->assertJsonPath('data.0.id', $proposal->id);

        // Show proposal
        $this->getJson("/api/instructor/grade-proposals/{$proposal->id}")
            ->assertOk()
            ->assertJsonPath('data.proposed_marks', '12.00');

        // Accept via API
        $this->postJson("/api/instructor/grade-proposals/{$proposal->id}/accept", [
            'reason' => 'Accepted via API',
        ])
            ->assertOk()
            ->assertJsonPath('data.status', 'accepted');
    }

    public function test_rubric_criterion_grading_and_validation(): void
    {
        [$studentUser, $student] = $this->createStudentWithUser();
        $instructor = $this->createInstructorUser();
        $answer = $this->createAttemptAnswer($student);

        $rubric = Rubric::query()->create([
            'name' => 'Essay Rubric',
            'version' => 1,
            'is_active' => true,
        ]);

        $criterion1 = RubricCriterion::query()->create([
            'rubric_id' => $rubric->id,
            'name' => 'Clarity',
            'max_marks' => 10,
            'weight' => 1,
            'position' => 1,
        ]);

        $criterion2 = RubricCriterion::query()->create([
            'rubric_id' => $rubric->id,
            'name' => 'Accuracy',
            'max_marks' => 10,
            'weight' => 1,
            'position' => 2,
        ]);

        $graded = app(GradeWithRubric::class)->handle($answer, [
            [
                'rubric_criterion_id' => $criterion1->id,
                'marks_awarded' => 9.0,
                'comment' => 'Very clear explanation',
            ],
            [
                'rubric_criterion_id' => $criterion2->id,
                'marks_awarded' => 8.5,
                'comment' => 'Minor inaccuracy in second paragraph',
            ],
        ], $instructor->id, 'Well done');

        $this->assertSame('17.50', (string) $graded->marks_awarded);
        $this->assertDatabaseHas('attempt_answer_criteria', [
            'attempt_answer_id' => $answer->id,
            'rubric_criterion_id' => $criterion1->id,
            'marks_awarded' => '9.00',
            'comment' => 'Very clear explanation',
        ]);

        // Validate exception when marks exceed max marks
        $this->expectException(\InvalidArgumentException::class);
        app(GradeWithRubric::class)->handle($answer, [
            [
                'rubric_criterion_id' => $criterion1->id,
                'marks_awarded' => 15.0, // Exceeds max_marks 10
            ],
        ], $instructor->id);
    }

    public function test_student_mastery_explanation_authorization_and_scoping(): void
    {
        [$student1User, $student1] = $this->createStudentWithUser();
        [$student2User, $student2] = $this->createStudentWithUser();

        $topic = Topic::query()->create([
            'crm_external_id' => 'TOP-EXPLAIN',
            'name' => 'Genetics',
            'is_active' => true,
        ]);

        MasteryScore::query()->create([
            'student_id' => $student1->id,
            'topic_id' => $topic->id,
            'score' => 75.50,
            'band' => 'developing',
            'confidence' => 0.80,
            'evidence_count' => 4,
            'calculated_at' => now(),
        ]);

        MasteryEvidence::query()->create([
            'student_id' => $student1->id,
            'topic_id' => $topic->id,
            'raw_score' => 80.00,
            'difficulty_weight' => 1,
            'recency_weight' => 1,
            'observation_weight' => 1,
            'contribution_weight' => 1,
            'observed_at' => now(),
        ]);

        // Student 1 requesting own explanation -> 200 OK
        Sanctum::actingAs($student1User, ['*']);
        $response = $this->getJson("/api/student/mastery/{$topic->id}/explanation");
        $response->assertOk()
            ->assertJsonPath('data.topic.id', $topic->id)
            ->assertJsonPath('data.score', '75.50')
            ->assertJsonCount(1, 'data.evidence')
            ->assertJsonPath('data.evidence.0.assessment', null);
        $this->assertNotEmpty($response->json('data.summary'));
        $this->assertStringContainsString('1 of 1', $response->json('data.summary'));

        Sanctum::actingAs($student2User, ['*']);
        $this->getJson("/api/student/mastery/{$topic->id}/explanation")
            ->assertOk()
            ->assertJsonPath('data.score', null)
            ->assertJsonPath('data.summary', 'No released answers have been recorded for this topic yet.');
    }

    public function test_smart_group_and_semantics(): void
    {
        [$user1, $student1] = $this->createStudentWithUser();
        [$user2, $student2] = $this->createStudentWithUser();

        $topic = Topic::query()->create([
            'crm_external_id' => 'TOP-AND',
            'name' => 'Physics',
            'is_active' => true,
        ]);

        MasteryScore::query()->create([
            'student_id' => $student1->id,
            'topic_id' => $topic->id,
            'score' => 90,
            'band' => 'strong',
            'confidence' => 0.95,
            'evidence_count' => 5,
            'calculated_at' => now(),
        ]);

        MasteryScore::query()->create([
            'student_id' => $student2->id,
            'topic_id' => $topic->id,
            'score' => 50,
            'band' => 'weak',
            'confidence' => 0.95,
            'evidence_count' => 5,
            'calculated_at' => now(),
        ]);

        $group = app(CreateSmartGroup::class)->handle([
            'name' => 'High Mastery Group',
            'purpose' => 'For advanced learners',
        ], [
            'operator' => SmartGroupLogicalOperatorEnum::AND->value,
            'conditions' => [
                [
                    'field' => 'topic_mastery',
                    'topic_id' => $topic->id,
                    'operator' => '>=',
                    'value' => 80,
                ],
                [
                    'field' => 'mastery_band',
                    'topic_id' => $topic->id,
                    'operator' => '=',
                    'value' => 'strong',
                ],
            ],
        ]);

        app(EvaluateSmartGroup::class)->handle($group);

        $members = $group->fresh()->smartGroupMemberships()->pluck('student_id')->all();
        $this->assertContains($student1->id, $members);
        $this->assertNotContains($student2->id, $members);

        // Verify preview parity
        $preview = app(PreviewSmartGroup::class)->handle($group);
        $this->assertSame(1, $preview['count']);
        $this->assertContains($student1->id, $preview['student_ids']);
    }

    public function test_smart_group_or_semantics(): void
    {
        [$user1, $student1] = $this->createStudentWithUser();
        [$user2, $student2] = $this->createStudentWithUser();

        $topic1 = Topic::query()->create(['crm_external_id' => 'TOP-OR1', 'name' => 'Topic 1', 'is_active' => true]);
        $topic2 = Topic::query()->create(['crm_external_id' => 'TOP-OR2', 'name' => 'Topic 2', 'is_active' => true]);

        MasteryScore::query()->create([
            'student_id' => $student1->id,
            'topic_id' => $topic1->id,
            'score' => 95,
            'band' => 'strong',
            'confidence' => 0.95,
            'evidence_count' => 5,
            'calculated_at' => now(),
        ]);

        MasteryScore::query()->create([
            'student_id' => $student2->id,
            'topic_id' => $topic2->id,
            'score' => 92,
            'band' => 'strong',
            'confidence' => 0.95,
            'evidence_count' => 5,
            'calculated_at' => now(),
        ]);

        $group = app(CreateSmartGroup::class)->handle([
            'name' => 'Either Topic Mastery Group',
        ], [
            'operator' => SmartGroupLogicalOperatorEnum::OR->value,
            'conditions' => [
                [
                    'field' => 'topic_mastery',
                    'topic_id' => $topic1->id,
                    'operator' => '>=',
                    'value' => 90,
                ],
                [
                    'field' => 'topic_mastery',
                    'topic_id' => $topic2->id,
                    'operator' => '>=',
                    'value' => 90,
                ],
            ],
        ]);

        app(EvaluateSmartGroup::class)->handle($group);

        $members = $group->fresh()->smartGroupMemberships()->pluck('student_id')->all();
        $this->assertContains($student1->id, $members);
        $this->assertContains($student2->id, $members);
    }

    public function test_instructor_weakness_map_respects_delivery_scope(): void
    {
        $instructor1 = $this->createInstructorUser();
        $instructor2 = $this->createInstructorUser();
        [$studentUser1, $student1] = $this->createStudentWithUser();
        [$studentUser2, $student2] = $this->createStudentWithUser();

        $diploma = Diploma::query()->create(['crm_external_id' => 'DIP-1', 'name' => 'Science Diploma', 'is_active' => true]);
        $course = Course::query()->create(['diploma_id' => $diploma->id, 'crm_external_id' => 'CRS-1', 'name' => 'Science', 'is_active' => true]);
        $crmGroup1 = CrmGroup::query()->create([
            'course_id' => $course->id,
            'crm_external_id' => 'GRP-1',
            'name' => 'Class A',
            'is_active' => true,
        ]);
        $crmGroup2 = CrmGroup::query()->create([
            'course_id' => $course->id,
            'crm_external_id' => 'GRP-2',
            'name' => 'Class B',
            'is_active' => true,
        ]);

        Enrolment::query()->create([
            'student_id' => $student1->id,
            'crm_group_id' => $crmGroup1->id,
            'crm_external_id' => 'ENR-1',
            'status' => 'enrolled',
        ]);
        Enrolment::query()->create([
            'student_id' => $student2->id,
            'crm_group_id' => $crmGroup2->id,
            'crm_external_id' => 'ENR-2',
            'status' => 'enrolled',
        ]);

        InstructorScope::query()->create([
            'instructor_id' => $instructor1->id,
            'course_id' => $course->id,
            'crm_group_id' => $crmGroup1->id,
        ]);
        InstructorScope::query()->create([
            'instructor_id' => $instructor2->id,
            'course_id' => $course->id,
            'crm_group_id' => $crmGroup2->id,
        ]);

        $topic = Topic::query()->create(['crm_external_id' => 'TOP-WKN', 'name' => 'Weak Topic', 'is_active' => true]);

        MasteryScore::query()->create([
            'student_id' => $student1->id,
            'topic_id' => $topic->id,
            'score' => 45,
            'band' => 'weak',
            'confidence' => 0.50,
            'evidence_count' => 2,
            'calculated_at' => now(),
        ]);
        MasteryScore::query()->create([
            'student_id' => $student2->id,
            'topic_id' => $topic->id,
            'score' => 40,
            'band' => 'weak',
            'confidence' => 0.50,
            'evidence_count' => 2,
            'calculated_at' => now(),
        ]);

        // Instructor 1 should only see student 1
        Sanctum::actingAs($instructor1, ['*']);
        $response1 = $this->getJson('/api/instructor/mastery/weakness-map?threshold=60');
        $response1->assertOk();
        $data1 = $response1->json('data');
        $this->assertArrayHasKey($topic->id, $data1);
        $studentIdsInScope1 = collect($data1[$topic->id])->pluck('student_id')->all();
        $this->assertContains($student1->id, $studentIdsInScope1);
        $this->assertNotContains($student2->id, $studentIdsInScope1);
    }

    public function test_result_release_requires_proper_authorization(): void
    {
        $instructor = $this->createInstructorUser();
        $admin = $this->createAdminUser();
        [$studentUser, $student] = $this->createStudentWithUser();

        $assessment = Assessment::query()->create([
            'created_by' => $admin->id,
            'title' => 'Final Exam',
            'type' => 'graded',
            'status' => 'published',
            'is_graded' => true,
        ]);

        $form = AssessmentForm::query()->create([
            'assessment_id' => $assessment->id,
            'form_index' => 1,
            'version' => '1',
            'deterministic_seed' => 'seed-release',
        ]);

        Attempt::query()->create([
            'assessment_id' => $assessment->id,
            'form_id' => $form->id,
            'student_id' => $student->id,
            'started_at' => now()->subHour(),
            'state' => 'submitted',
            'submitted_at' => now(),
        ]);

        // Regular instructor cannot release results without admin permission
        Sanctum::actingAs($instructor, ['*']);
        $respInstructor = $this->postJson("/api/instructor/assessments/{$assessment->id}/release-results");
        $respInstructor->assertForbidden();

        // Academic administrator can release results
        Sanctum::actingAs($admin, ['*']);
        $respAdmin = $this->postJson("/api/instructor/assessments/{$assessment->id}/release-results");
        $respAdmin->assertOk()
            ->assertJsonPath('data.status', 'released');
    }

    public function test_instructor_without_scope_cannot_view_grade_proposal(): void
    {
        [$studentUser, $student] = $this->createStudentWithUser();
        $instructor = $this->createInstructorUser();
        $answer = $this->createAttemptAnswer($student);

        $proposal = GradeProposal::query()->create([
            'attempt_answer_id' => $answer->id,
            'model_version' => 'mock-ai-v1',
            'proposed_marks' => 10.00,
            'confidence' => 0.90,
            'justification' => 'Scoped check.',
            'status' => GradeProposalStatus::PENDING,
        ]);

        Sanctum::actingAs($instructor, ['*']);
        $this->getJson("/api/instructor/grade-proposals/{$proposal->id}")
            ->assertForbidden();
        $this->postJson("/api/instructor/grade-proposals/{$proposal->id}/accept", [
            'reason' => 'Should be denied',
        ])->assertForbidden();
    }

    public function test_released_grade_correction_writes_full_audit_trail(): void
    {
        $admin = $this->createAdminUser();
        [$studentUser, $student] = $this->createStudentWithUser();
        $answer = $this->createAttemptAnswer($student);
        $answer->update(['marks_awarded' => 12, 'grading_status' => 'manually_graded']);

        Sanctum::actingAs($admin, ['*']);
        $this->postJson("/api/instructor/assessments/{$answer->attempt->assessment_id}/release-results")
            ->assertOk();

        $updated = app(\App\Actions\Grading\CorrectReleasedGrade::class)->handle(
            $answer->fresh(),
            14.0,
            (string) $admin->id,
            'Post-release adjustment'
        );

        $this->assertSame('14.00', (string) $updated->marks_awarded);
        $this->assertDatabaseHas('grade_change_audits', [
            'attempt_answer_id' => $answer->id,
            'reason' => 'Post-release adjustment',
        ]);
    }

    private function grantInstructorScope(User $instructor, Student $student): void
    {
        $diploma = Diploma::query()->create([
            'crm_external_id' => 'DIP-SCOPE-'.$instructor->id,
            'name' => 'Scope Diploma',
            'is_active' => true,
        ]);
        $course = Course::query()->create([
            'diploma_id' => $diploma->id,
            'crm_external_id' => 'CRS-SCOPE-'.$instructor->id,
            'name' => 'Scope Course',
            'is_active' => true,
        ]);
        $crmGroup = CrmGroup::query()->create([
            'course_id' => $course->id,
            'crm_external_id' => 'GRP-SCOPE-'.$instructor->id,
            'name' => 'Scope Group',
            'is_active' => true,
        ]);
        Enrolment::query()->create([
            'student_id' => $student->id,
            'crm_group_id' => $crmGroup->id,
            'crm_external_id' => 'ENR-SCOPE-'.$student->id,
            'status' => 'enrolled',
        ]);
        InstructorScope::query()->create([
            'instructor_id' => $instructor->id,
            'course_id' => $course->id,
            'crm_group_id' => $crmGroup->id,
        ]);
    }
}
