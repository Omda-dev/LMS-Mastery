<?php

namespace Tests\Feature;

use App\Actions\Grading\AcceptGradeProposal;
use App\Actions\Grading\AdjustGradeProposal;
use App\Actions\Grading\CorrectReleasedGrade;
use App\Actions\Grading\CreateGradeProposal;
use App\Actions\Grading\GradeObjectiveAnswer;
use App\Actions\Grading\GradeShortAnswer;
use App\Actions\Grading\GradeWithRubric;
use App\Actions\Grading\RejectGradeProposal;
use App\Actions\Grading\ReleaseAssessmentResult;
use App\Actions\Grading\ScheduleAssessmentResultRelease;
use App\Actions\Groups\CreateSmartGroup;
use App\Actions\Groups\EvaluateSmartGroup;
use App\Actions\Groups\PreviewSmartGroup;
use App\Actions\Groups\ReevaluateSmartGroupsForStudent;
use App\Actions\Mastery\RecalculateMastery;
use App\Actions\Mastery\SeedDiagnosticMastery;
use App\Contracts\AI\AiGradingClientInterface;
use App\Enums\AssessmentStatus;
use App\Enums\AssessmentType;
use App\Enums\AttemptState;
use App\Enums\Enums\MasteryBandEnum;
use App\Enums\GradeProposalStatus;
use App\Enums\GradingSource;
use App\Enums\GradingStatus;
use App\Enums\GroupStatus;
use App\Enums\GroupType;
use App\Enums\QuestionDifficulty;
use App\Enums\QuestionStatus;
use App\Enums\QuestionType;
use App\Enums\ResultReleaseModeEnum;
use App\Enums\ResultReleaseStatusEnum;
use App\Enums\RoleEnum;
use App\Enums\SmartGroupConditionFieldEnum;
use App\Enums\SmartGroupConditionOperatorEnum;
use App\Enums\SmartGroupLogicalOperatorEnum;
use App\Events\MasteryEvidenceChanged;
use App\Events\MasteryScoreChanged;
use App\Listeners\RecalculateStudentMastery;
use App\Listeners\ReevaluateSmartGroupsAfterMasteryChanged;
use App\Models\AcademicNode;
use App\Models\Assessment;
use App\Models\AssessmentBlueprint;
use App\Models\AssessmentBlueprintRow;
use App\Models\AssessmentBlueprintTypeCount;
use App\Models\AssessmentForm;
use App\Models\AssessmentFormQuestion;
use App\Models\AssessmentResultRelease;
use App\Models\Attempt;
use App\Models\AttemptAnswer;
use App\Models\Course;
use App\Models\CrmGroup;
use App\Models\Diploma;
use App\Models\Enrolment;
use App\Models\FormItem;
use App\Models\GradeChangeAudit;
use App\Models\GradeProposal;
use App\Models\GradeProposalDecision;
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
use App\Services\Grading\GradingService;
use App\Services\Mastery\MasteryCalculationService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class Sprint3FullJourneyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, RoleSeeder::class, RolePermissionSeeder::class]);
    }

    private function createStudentUser(): array
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::STUDENT->value);
        $student = Student::query()->create([
            'user_id' => $user->id,
            'external_id' => 'STD-' . $user->id,
            'full_name' => 'Student ' . $user->id,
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

    private function createAcademicAdminUser(): User
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value);

        return $user;
    }

    // =========================================================================
    // 1. MST-US-013B / MST-72: ACADEMIC ATTACHMENT GOVERNANCE
    // =========================================================================

    public function test_academic_attachment_governance_session_quiz_uniqueness_and_multi_level_assignments(): void
    {
        $admin = $this->createAcademicAdminUser();
        $instructor = $this->createInstructorUser();

        Sanctum::actingAs($admin, ['*']);

        // Step 1: Create Academic Hierarchy (Diploma -> Course -> Session)
        $diploma = AcademicNode::query()->create([
            'title' => 'Software Engineering Diploma',
            'level' => 'diploma',
            'status' => 'active',
        ]);

        $course = AcademicNode::query()->create([
            'title' => 'Fullstack Web Development',
            'level' => 'course',
            'parent_id' => $diploma->id,
            'status' => 'active',
        ]);

        $session = AcademicNode::query()->create([
            'title' => 'Session 1: Backend Architecture',
            'level' => 'session',
            'parent_id' => $course->id,
            'status' => 'active',
        ]);

        Sanctum::actingAs($instructor, ['*']);

        // Step 2: Session has at most 1 quiz
        $resQuiz1 = $this->postJson("/api/work-placements/nodes/{$session->id}/quiz", [
            'name' => 'Session 1 Mastery Quiz',
        ]);
        $resQuiz1->assertCreated();

        // Duplicate quiz attach on same session is rejected (422 duplicate error)
        $resQuiz2 = $this->postJson("/api/work-placements/nodes/{$session->id}/quiz", [
            'name' => 'Session 1 Duplicate Quiz',
        ]);
        $this->assertTrue(in_array($resQuiz2->status(), [409, 422], true));

        // Quiz cannot attach to course or diploma levels
        $resCourseQuiz = $this->postJson("/api/work-placements/nodes/{$course->id}/quiz", [
            'name' => 'Invalid Course Quiz',
        ]);
        $resCourseQuiz->assertStatus(422);

        // Step 3: Assignments can attach at all 3 levels (Session, Course, Diploma)
        $resAssignSession = $this->postJson("/api/work-placements/nodes/{$session->id}/assignment", [
            'name' => 'Session Assignment 1',
        ]);
        $resAssignSession->assertCreated();

        $resAssignCourse = $this->postJson("/api/work-placements/nodes/{$course->id}/assignment", [
            'name' => 'Course Midterm Project',
        ]);
        $resAssignCourse->assertCreated();

        $resAssignDiploma = $this->postJson("/api/work-placements/nodes/{$diploma->id}/assignment", [
            'name' => 'Diploma Capstone Project',
        ]);
        $resAssignDiploma->assertCreated();

        // Step 4: Clear parent exposure hierarchy
        $session->load('parent.parent');
        $this->assertSame($course->id, $session->parent->id);
        $this->assertSame($diploma->id, $session->parent->parent->id);
    }

    // =========================================================================
    // 2. MST-US-015 / MST-29: RULE-BASED SMART GROUPS
    // =========================================================================

    public function test_smart_group_criteria_and_logical_operators_preview_and_evaluation(): void
    {
        [$user1, $student1] = $this->createStudentUser();
        [$user2, $student2] = $this->createStudentUser();
        [$user3, $student3] = $this->createStudentUser();

        $topic = Topic::query()->create([
            'crm_external_id' => 'TOP-SG-' . uniqid(),
            'name' => 'Data Structures',
            'is_active' => true,
        ]);

        // Student 1: High mastery, 4 attempts
        MasteryScore::query()->create([
            'student_id' => $student1->id,
            'topic_id' => $topic->id,
            'score' => 88.0,
            'band' => 'strong',
            'confidence' => 0.9,
            'evidence_count' => 5,
            'calculated_at' => now(),
        ]);

        // Student 2: Developing mastery, 1 attempt
        MasteryScore::query()->create([
            'student_id' => $student2->id,
            'topic_id' => $topic->id,
            'score' => 65.0,
            'band' => 'developing',
            'confidence' => 0.6,
            'evidence_count' => 3,
            'calculated_at' => now(),
        ]);

        // Student 3: Weak mastery
        MasteryScore::query()->create([
            'student_id' => $student3->id,
            'topic_id' => $topic->id,
            'score' => 42.0,
            'band' => 'weak',
            'confidence' => 0.4,
            'evidence_count' => 2,
            'calculated_at' => now(),
        ]);

        // Test 1: AND Logic (topic_mastery >= 80 AND mastery_band = 'strong')
        $groupAnd = app(CreateSmartGroup::class)->handle([
            'name' => 'High Mastery Cohort',
            'purpose' => 'Remedial/Acceleration non-graded targeting',
        ], [
            'operator' => SmartGroupLogicalOperatorEnum::AND->value,
            'conditions' => [
                [
                    'field' => SmartGroupConditionFieldEnum::TOPIC_MASTERY->value,
                    'topic_id' => $topic->id,
                    'operator' => SmartGroupConditionOperatorEnum::GREATER_THAN_OR_EQUAL->value,
                    'value' => 80,
                ],
                [
                    'field' => SmartGroupConditionFieldEnum::MASTERY_BAND->value,
                    'topic_id' => $topic->id,
                    'operator' => SmartGroupConditionOperatorEnum::EQUAL->value,
                    'value' => 'strong',
                ],
            ],
        ]);
        $groupAnd->update(['status' => GroupStatus::ACTIVE->value]);

        // Preview parity without side-effects
        $previewAnd = app(PreviewSmartGroup::class)->handle($groupAnd);
        $this->assertSame(1, $previewAnd['count']);
        $this->assertContains($student1->id, $previewAnd['student_ids']);

        // Evaluate and commit
        app(EvaluateSmartGroup::class)->handle($groupAnd);
        $membersAnd = $groupAnd->fresh()->smartGroupMemberships()->pluck('student_id')->all();
        $this->assertSame([$student1->id], $membersAnd);

        // Test 2: OR Logic (mastery_band = 'weak' OR mastery_band = 'developing')
        $groupOr = app(CreateSmartGroup::class)->handle([
            'name' => 'Support Needed Group',
            'purpose' => 'Targeted tutoring',
        ], [
            'operator' => SmartGroupLogicalOperatorEnum::OR->value,
            'conditions' => [
                [
                    'field' => SmartGroupConditionFieldEnum::MASTERY_BAND->value,
                    'topic_id' => $topic->id,
                    'operator' => SmartGroupConditionOperatorEnum::EQUAL->value,
                    'value' => 'weak',
                ],
                [
                    'field' => SmartGroupConditionFieldEnum::MASTERY_BAND->value,
                    'topic_id' => $topic->id,
                    'operator' => SmartGroupConditionOperatorEnum::EQUAL->value,
                    'value' => 'developing',
                ],
            ],
        ]);
        $groupOr->update(['status' => GroupStatus::ACTIVE->value]);

        app(EvaluateSmartGroup::class)->handle($groupOr);
        $membersOr = $groupOr->fresh()->smartGroupMemberships()->pluck('student_id')->all();
        $this->assertContains($student2->id, $membersOr);
        $this->assertContains($student3->id, $membersOr);
        $this->assertNotContains($student1->id, $membersOr);

        // Test 3: Event-Driven re-evaluation when student mastery changes
        $student3Score = MasteryScore::query()->where('student_id', $student3->id)->where('topic_id', $topic->id)->first();
        $student3Score->update(['score' => 85.0, 'band' => 'strong']);

        app(ReevaluateSmartGroupsForStudent::class)->handle($student3->id);

        $updatedMembersAnd = $groupAnd->fresh()->smartGroupMemberships()->pluck('student_id')->all();
        $this->assertContains($student3->id, $updatedMembersAnd);
    }

    // =========================================================================
    // 3. MST-US-032 / MST-46: OBJECTIVE & SHORT-ANSWER GRADING + PERF BENCHMARK
    // =========================================================================

    public function test_objective_grading_all_types_and_short_answer_fuzzy_matching(): void
    {
        [$user, $student] = $this->createStudentUser();

        $assessment = Assessment::query()->create([
            'created_by' => $user->id,
            'title' => 'Objective Exam',
            'type' => 'graded',
            'status' => 'published',
            'is_graded' => true,
        ]);

        $form = AssessmentForm::query()->create([
            'assessment_id' => $assessment->id,
            'form_index' => 1,
            'version' => '1',
            'deterministic_seed' => 'seed-grading',
        ]);

        $topic = Topic::query()->create([
            'crm_external_id' => 'TOP-OBJ-' . uniqid(),
            'name' => 'Math & Logic',
            'is_active' => true,
        ]);

        // 1. Single Choice
        $qSC = Question::query()->create([
            'topic_id' => $topic->id,
            'source' => 'human_authored',
            'status' => 'approved',
            'difficulty' => 'easy',
            'mark' => 5,
            'language' => 'en',
        ]);
        $qvSC = QuestionVersion::query()->create([
            'question_id' => $qSC->id,
            'version' => 1,
            'type' => 'single_choice',
            'answer_key' => ['B'],
            'configuration' => [],
        ]);
        $fiSC = FormItem::query()->create(['form_id' => $form->id, 'question_version_id' => $qvSC->id, 'position' => 1]);

        // 2. Multiple Response
        $qMR = Question::query()->create([
            'topic_id' => $topic->id,
            'source' => 'human_authored',
            'status' => 'approved',
            'difficulty' => 'medium',
            'mark' => 10,
            'language' => 'en',
        ]);
        $qvMR = QuestionVersion::query()->create([
            'question_id' => $qMR->id,
            'version' => 1,
            'type' => 'multiple_response',
            'answer_key' => ['A', 'C'],
            'configuration' => [],
        ]);
        $fiMR = FormItem::query()->create(['form_id' => $form->id, 'question_version_id' => $qvMR->id, 'position' => 2]);

        // 3. True / False
        $qTF = Question::query()->create([
            'topic_id' => $topic->id,
            'source' => 'human_authored',
            'status' => 'approved',
            'difficulty' => 'easy',
            'mark' => 4,
            'language' => 'en',
        ]);
        $qvTF = QuestionVersion::query()->create([
            'question_id' => $qTF->id,
            'version' => 1,
            'type' => 'true_false',
            'answer_key' => ['true'],
            'configuration' => [],
        ]);
        $fiTF = FormItem::query()->create(['form_id' => $form->id, 'question_version_id' => $qvTF->id, 'position' => 3]);

        // 4. Numeric with tolerance
        $qNum = Question::query()->create([
            'topic_id' => $topic->id,
            'source' => 'human_authored',
            'status' => 'approved',
            'difficulty' => 'medium',
            'mark' => 8,
            'language' => 'en',
            'correct_answer' => ['tolerance' => 0.05],
        ]);
        $qvNum = QuestionVersion::query()->create([
            'question_id' => $qNum->id,
            'version' => 1,
            'type' => 'numeric',
            'answer_key' => ['3.1415'],
            'configuration' => [],
        ]);
        $fiNum = FormItem::query()->create(['form_id' => $form->id, 'question_version_id' => $qvNum->id, 'position' => 4]);

        // Create attempt and submitted answers
        $attempt = Attempt::query()->create([
            'assessment_id' => $assessment->id,
            'form_id' => $form->id,
            'student_id' => $student->id,
            'started_at' => now()->subMinutes(20),
            'state' => AttemptState::SUBMITTED->value,
            'submitted_at' => now(),
        ]);

        $ansSC = AttemptAnswer::query()->create([
            'attempt_id' => $attempt->id,
            'form_item_id' => $fiSC->id,
            'question_version_id' => $qvSC->id,
            'answer' => ['B'],
            'grading_status' => GradingStatus::PENDING->value,
        ]);

        $ansMR = AttemptAnswer::query()->create([
            'attempt_id' => $attempt->id,
            'form_item_id' => $fiMR->id,
            'question_version_id' => $qvMR->id,
            'answer' => ['C', 'A'], // Order independent
            'grading_status' => GradingStatus::PENDING->value,
        ]);

        $ansTF = AttemptAnswer::query()->create([
            'attempt_id' => $attempt->id,
            'form_item_id' => $fiTF->id,
            'question_version_id' => $qvTF->id,
            'answer' => ['true'],
            'grading_status' => GradingStatus::PENDING->value,
        ]);

        $ansNum = AttemptAnswer::query()->create([
            'attempt_id' => $attempt->id,
            'form_item_id' => $fiNum->id,
            'question_version_id' => $qvNum->id,
            'answer' => ['3.14'], // Within tolerance 0.05
            'grading_status' => GradingStatus::PENDING->value,
        ]);

        // Run Grading Engine
        app(GradingService::class)->grade($attempt->fresh()->load('answers.questionVersion.question'));

        $this->assertSame('5.00', (string) $ansSC->fresh()->marks_awarded);
        $this->assertSame(GradingStatus::AUTO_GRADED->value, $ansSC->fresh()->grading_status->value ?? $ansSC->fresh()->grading_status);

        $this->assertSame('10.00', (string) $ansMR->fresh()->marks_awarded);
        $this->assertSame(GradingStatus::AUTO_GRADED->value, $ansMR->fresh()->grading_status->value ?? $ansMR->fresh()->grading_status);

        $this->assertSame('4.00', (string) $ansTF->fresh()->marks_awarded);
        $this->assertSame(GradingStatus::AUTO_GRADED->value, $ansTF->fresh()->grading_status->value ?? $ansTF->fresh()->grading_status);

        $this->assertSame('8.00', (string) $ansNum->fresh()->marks_awarded);
        $this->assertSame(GradingStatus::AUTO_GRADED->value, $ansNum->fresh()->grading_status->value ?? $ansNum->fresh()->grading_status);

        // 5. Short Answer Exact and Fuzzy threshold tests
        $qSA1 = Question::query()->create([
            'topic_id' => $topic->id,
            'source' => 'human_authored',
            'status' => 'approved',
            'difficulty' => 'medium',
            'mark' => 15,
            'language' => 'en',
        ]);
        $qvSA1 = QuestionVersion::query()->create([
            'question_id' => $qSA1->id,
            'version' => 1,
            'type' => 'short_answer',
            'answer_key' => ['HyperText Transfer Protocol'],
            'configuration' => [],
        ]);
        $fiSA1 = FormItem::query()->create(['form_id' => $form->id, 'question_version_id' => $qvSA1->id, 'position' => 5]);

        $qSA2 = Question::query()->create([
            'topic_id' => $topic->id,
            'source' => 'human_authored',
            'status' => 'approved',
            'difficulty' => 'medium',
            'mark' => 15,
            'language' => 'en',
        ]);
        $qvSA2 = QuestionVersion::query()->create([
            'question_id' => $qSA2->id,
            'version' => 1,
            'type' => 'short_answer',
            'answer_key' => ['HyperText Transfer Protocol'],
            'configuration' => [],
        ]);
        $fiSA2 = FormItem::query()->create(['form_id' => $form->id, 'question_version_id' => $qvSA2->id, 'position' => 6]);

        // Exact match (100% similarity >= 90) -> full marks
        $ansSAExact = AttemptAnswer::query()->create([
            'attempt_id' => $attempt->id,
            'form_item_id' => $fiSA1->id,
            'question_version_id' => $qvSA1->id,
            'answer' => ['HyperText Transfer Protocol'],
            'grading_status' => GradingStatus::PENDING->value,
        ]);
        app(GradeShortAnswer::class)->handle($ansSAExact, 100.0);
        $this->assertSame('15.00', (string) $ansSAExact->fresh()->marks_awarded);

        // Borderline match (85% similarity between 80 and 89) -> routes to human review
        $ansSABorderline = AttemptAnswer::query()->create([
            'attempt_id' => $attempt->id,
            'form_item_id' => $fiSA2->id,
            'question_version_id' => $qvSA2->id,
            'answer' => ['Hypertext Transfr Protocol'],
            'grading_status' => GradingStatus::PENDING->value,
        ]);
        app(GradeShortAnswer::class)->handle($ansSABorderline, 85.0);
        $this->assertSame(GradingStatus::REVIEW_REQUIRED->value, $ansSABorderline->fresh()->grading_status->value ?? $ansSABorderline->fresh()->grading_status);
        $this->assertNull($ansSABorderline->fresh()->marks_awarded);
    }

    public function test_nfr_perf_03_objective_grading_60_items_under_2_seconds(): void
    {
        [$user, $student] = $this->createStudentUser();

        $assessment = Assessment::query()->create([
            'created_by' => $user->id,
            'title' => '60-Item High Capacity Benchmark Exam',
            'type' => 'graded',
            'status' => 'published',
            'is_graded' => true,
        ]);

        $form = AssessmentForm::query()->create([
            'assessment_id' => $assessment->id,
            'form_index' => 1,
            'version' => '1',
            'deterministic_seed' => 'seed-perf-60',
        ]);

        $topic = Topic::query()->create([
            'crm_external_id' => 'TOP-PERF-' . uniqid(),
            'name' => 'General Science',
            'is_active' => true,
        ]);

        $attempt = Attempt::query()->create([
            'assessment_id' => $assessment->id,
            'form_id' => $form->id,
            'student_id' => $student->id,
            'started_at' => now()->subMinutes(30),
            'state' => AttemptState::SUBMITTED->value,
            'submitted_at' => now(),
        ]);

        for ($i = 1; $i <= 60; $i++) {
            $question = Question::query()->create([
                'topic_id' => $topic->id,
                'source' => 'human_authored',
                'status' => 'approved',
                'difficulty' => 'easy',
                'mark' => 2,
                'language' => 'en',
            ]);
            $version = QuestionVersion::query()->create([
                'question_id' => $question->id,
                'version' => 1,
                'type' => 'single_choice',
                'answer_key' => ['A'],
                'configuration' => [],
            ]);
            $formItem = FormItem::query()->create([
                'form_id' => $form->id,
                'question_version_id' => $version->id,
                'position' => $i,
            ]);
            AttemptAnswer::query()->create([
                'attempt_id' => $attempt->id,
                'form_item_id' => $formItem->id,
                'question_version_id' => $version->id,
                'answer' => ['A'],
                'grading_status' => GradingStatus::PENDING->value,
            ]);
        }

        // Measure execution time
        $startTime = microtime(true);
        app(GradingService::class)->grade($attempt->fresh()->load('answers.questionVersion.question'));
        $durationSeconds = microtime(true) - $startTime;

        $this->assertLessThanOrEqual(2.0, $durationSeconds, "Objective grading of 60 items took {$durationSeconds}s, exceeding 2s SLA.");
        $this->assertSame(60, $attempt->answers()->where('grading_status', GradingStatus::AUTO_GRADED->value)->count());
        $this->assertSame('120.00', (string) $attempt->fresh()->score);
    }

    // =========================================================================
    // 4. MST-US-033 / MST-47: HUMAN-CONTROLLED AI GRADING PROPOSALS
    // =========================================================================

    public function test_ai_grading_proposal_lifecycle_human_governance_and_metrics(): void
    {
        [$studentUser, $student] = $this->createStudentUser();
        $instructor = $this->createInstructorUser();
        $admin = $this->createAcademicAdminUser();

        // Setup delivery scope so instructor has authorization
        $diploma = Diploma::query()->create(['crm_external_id' => 'DIP-AI-' . uniqid(), 'name' => 'AI Diploma', 'is_active' => true]);
        $course = Course::query()->create(['diploma_id' => $diploma->id, 'crm_external_id' => 'CRS-AI-' . uniqid(), 'name' => 'AI Course', 'is_active' => true]);
        $crmGroup = CrmGroup::query()->create(['course_id' => $course->id, 'crm_external_id' => 'GRP-AI-' . uniqid(), 'name' => 'AI Class', 'is_active' => true]);
        Enrolment::query()->create(['student_id' => $student->id, 'crm_group_id' => $crmGroup->id, 'crm_external_id' => 'ENR-AI-' . uniqid(), 'status' => 'enrolled']);
        InstructorScope::query()->create(['instructor_id' => $instructor->id, 'course_id' => $course->id, 'crm_group_id' => $crmGroup->id]);

        $assessment = Assessment::query()->create(['created_by' => $admin->id, 'title' => 'Essay Exam', 'type' => 'graded', 'status' => 'published', 'is_graded' => true]);
        $form = AssessmentForm::query()->create(['assessment_id' => $assessment->id, 'form_index' => 1, 'version' => '1', 'deterministic_seed' => 'seed-ai']);
        $topic = Topic::query()->create(['crm_external_id' => 'TOP-AI-' . uniqid(), 'name' => 'AI Ethics', 'is_active' => true]);
        $question = Question::query()->create(['topic_id' => $topic->id, 'source' => 'human_authored', 'status' => 'approved', 'difficulty' => 'hard', 'mark' => 20, 'language' => 'en']);
        $version = QuestionVersion::query()->create(['question_id' => $question->id, 'version' => 1, 'type' => 'open_response', 'answer_key' => ['Key points'], 'configuration' => []]);
        $formItem = FormItem::query()->create(['form_id' => $form->id, 'question_version_id' => $version->id, 'position' => 1]);

        $attempt = Attempt::query()->create(['assessment_id' => $assessment->id, 'form_id' => $form->id, 'student_id' => $student->id, 'started_at' => now()->subHour(), 'state' => AttemptState::SUBMITTED->value, 'submitted_at' => now()]);
        $answer = AttemptAnswer::query()->create(['attempt_id' => $attempt->id, 'form_item_id' => $formItem->id, 'question_version_id' => $version->id, 'answer' => ['Student essay text'], 'grading_status' => GradingStatus::REVIEW_REQUIRED->value]);

        // Step 1: Low Confidence (<0.80) Proposal is routed directly to manual review (returns null)
        $fakeAiClientLow = new class implements AiGradingClientInterface {
            public function proposeGrade(AttemptAnswer $answer): ?array {
                return [
                    'proposed_marks' => 12.0,
                    'confidence' => 0.65, // Below 0.80 threshold
                    'justification' => 'Low confidence analysis',
                    'model_version' => 'ai-grader-v1',
                ];
            }
        };
        app()->instance(AiGradingClientInterface::class, $fakeAiClientLow);
        $lowProposal = app(CreateGradeProposal::class)->handle($answer);
        $this->assertNull($lowProposal);

        // Step 2: High Confidence (>=0.80) creates PENDING proposal
        $fakeAiClientHigh = new class implements AiGradingClientInterface {
            public function proposeGrade(AttemptAnswer $answer): ?array {
                return [
                    'proposed_marks' => 16.0,
                    'confidence' => 0.92,
                    'justification' => 'Comprehensive argumentation and clear structure',
                    'model_version' => 'ai-grader-v1',
                ];
            }
        };
        app()->instance(AiGradingClientInterface::class, $fakeAiClientHigh);
        $highProposal = app(CreateGradeProposal::class)->handle($answer);
        $this->assertInstanceOf(GradeProposal::class, $highProposal);
        $this->assertSame(GradeProposalStatus::PENDING, $highProposal->status);
        $this->assertSame('16.00', (string) $highProposal->proposed_marks);

        // Server-enforced rule: Answer marks remain unassigned until human decides
        $this->assertNull($answer->fresh()->marks_awarded);

        // Step 3: Human Accept Flow via API
        Sanctum::actingAs($instructor, ['*']);
        $acceptRes = $this->postJson("/api/instructor/grade-proposals/{$highProposal->id}/accept", [
            'reason' => 'Well-grounded AI evaluation',
        ]);
        $acceptRes->assertOk();
        $this->assertSame(GradeProposalStatus::ACCEPTED->value, $highProposal->fresh()->status->value ?? $highProposal->fresh()->status);
        $this->assertSame('16.00', (string) $answer->fresh()->marks_awarded);
        $this->assertSame('ai_proposed_human_accepted', $answer->fresh()->grading_source->value ?? $answer->fresh()->grading_source);
        $this->assertDatabaseHas('grade_proposal_decisions', [
            'proposal_id' => $highProposal->id,
            'decision' => 'accepted',
            'final_marks' => '16.00',
            'decided_by' => $instructor->id,
        ]);

        // Step 4: Human Adjust Flow
        $proposal2 = GradeProposal::query()->create([
            'attempt_answer_id' => $answer->id,
            'model_version' => 'ai-grader-v1',
            'proposed_marks' => 14.00,
            'confidence' => 0.88,
            'justification' => 'Fair essay',
            'status' => GradeProposalStatus::PENDING,
        ]);
        $adjustRes = $this->postJson("/api/instructor/grade-proposals/{$proposal2->id}/adjust", [
            'final_marks' => 17.50,
            'reason' => 'Bonus points for extra bibliography and originality',
        ]);
        $adjustRes->assertOk();
        $this->assertSame('17.50', (string) $answer->fresh()->marks_awarded);
        $this->assertDatabaseHas('grade_proposal_decisions', [
            'proposal_id' => $proposal2->id,
            'decision' => 'adjusted',
            'final_marks' => '17.50',
            'adjustment' => '3.50',
        ]);

        // Step 5: Human Reject Flow
        $proposal3 = GradeProposal::query()->create([
            'attempt_answer_id' => $answer->id,
            'model_version' => 'ai-grader-v1',
            'proposed_marks' => 18.00,
            'confidence' => 0.85,
            'justification' => 'High marks',
            'status' => GradeProposalStatus::PENDING,
        ]);
        $rejectRes = $this->postJson("/api/instructor/grade-proposals/{$proposal3->id}/reject", [
            'reason' => 'Hallucinated reasoning; factual mistakes present',
            'manual_marks' => 6.00,
        ]);
        $rejectRes->assertOk();
        $this->assertSame('6.00', (string) $answer->fresh()->marks_awarded);
        $this->assertDatabaseHas('grade_proposal_decisions', [
            'proposal_id' => $proposal3->id,
            'decision' => 'rejected',
            'final_marks' => '6.00',
        ]);
    }

    // =========================================================================
    // 5. MST-US-034 / MST-48: GRADE AUDIT & CONTROLLED RESULT RELEASE
    // =========================================================================

    public function test_grade_provenance_audit_trail_and_result_release_controls(): void
    {
        [$studentUser, $student] = $this->createStudentUser();
        $admin = $this->createAcademicAdminUser();

        $assessment = Assessment::query()->create([
            'created_by' => $admin->id,
            'title' => 'Controlled Release Exam',
            'type' => 'graded',
            'status' => 'published',
            'is_graded' => true,
        ]);

        $form = AssessmentForm::query()->create([
            'assessment_id' => $assessment->id,
            'form_index' => 1,
            'version' => '1',
            'deterministic_seed' => 'seed-release-ctrl',
        ]);

        $topic = Topic::query()->create([
            'crm_external_id' => 'TOP-REL-' . uniqid(),
            'name' => 'Release Security',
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
            'type' => 'single_choice',
            'answer_key' => ['A'],
            'configuration' => [],
        ]);

        $formItem = FormItem::query()->create([
            'form_id' => $form->id,
            'question_version_id' => $version->id,
            'position' => 1,
        ]);

        $attempt = Attempt::query()->create([
            'assessment_id' => $assessment->id,
            'form_id' => $form->id,
            'student_id' => $student->id,
            'started_at' => now()->subHour(),
            'state' => AttemptState::SUBMITTED->value,
            'submitted_at' => now(),
            'score' => 20.00,
            // Release now requires grading to be complete (see
            // AssessmentReleaseController::release()) — this attempt's only
            // answer is already AUTO_GRADED below, so graded_at reflects
            // that the attempt itself is fully graded and release-eligible.
            'graded_at' => now(),
        ]);

        $answer = AttemptAnswer::query()->create([
            'attempt_id' => $attempt->id,
            'form_item_id' => $formItem->id,
            'question_version_id' => $version->id,
            'answer' => ['A'],
            'marks_awarded' => 20.00,
            'grading_status' => GradingStatus::AUTO_GRADED->value,
            'grading_source' => GradingSource::AUTOMATIC->value,
            'graded_at' => now(),
        ]);

        // Step 1: Unreleased Score Privacy — student cannot view score before release
        Sanctum::actingAs($studentUser, ['*']);
        $respStudentUnreleased = $this->getJson("/api/student/attempts/{$attempt->id}");
        $respStudentUnreleased->assertOk();
        $this->assertNull($respStudentUnreleased->json('data.score'));
        $this->assertNull($respStudentUnreleased->json('data.released_at'));

        // Step 2: Immediate Release Mode
        Sanctum::actingAs($admin, ['*']);
        $respRelease = $this->postJson("/api/instructor/assessments/{$assessment->id}/release-results");
        $respRelease->assertOk();
        $this->assertNotNull($attempt->fresh()->released_at);

        // Step 3: Released Score Visibility — student can now view score
        Sanctum::actingAs($studentUser, ['*']);
        $respStudentReleased = $this->getJson("/api/student/attempts/{$attempt->id}");
        $respStudentReleased->assertOk();
        $this->assertSame(20.0, (float) $respStudentReleased->json('data.score'));
        $this->assertNotNull($respStudentReleased->json('data.released_at'));

        // Step 4: Released Grade Correction creates immutable append-only GradeChangeAudit
        $correctedAnswer = app(CorrectReleasedGrade::class)->handle(
            $answer->fresh(),
            18.50,
            (string) $admin->id,
            'Recalibration after student contest and review'
        );

        $this->assertSame('18.50', (string) $correctedAnswer->marks_awarded);
        $this->assertDatabaseHas('grade_change_audits', [
            'attempt_answer_id' => $answer->id,
            'reason' => 'Recalibration after student contest and review',
        ]);
    }

    // =========================================================================
    // 6. MST-US-035 / MST-49: DETERMINISTIC MASTERY SCORING
    // =========================================================================

    public function test_deterministic_mastery_scoring_formula_bands_and_threshold_reclassification(): void
    {
        $calcService = app(MasteryCalculationService::class);

        // Case 1: Insufficient observations (< 3) -> Band is INSUFFICIENT_DATA
        $obs1 = (new MasteryEvidence)->forceFill(['raw_score' => 1.0, 'difficulty_weight' => 1.0, 'recency_weight' => 1.0, 'observation_weight' => 1.0, 'observed_at' => now()]);
        $obs2 = (new MasteryEvidence)->forceFill(['raw_score' => 0.8, 'difficulty_weight' => 1.0, 'recency_weight' => 1.0, 'observation_weight' => 1.0, 'observed_at' => now()]);
        $insufficientResult = $calcService->calculate(collect([$obs1, $obs2]));
        $this->assertSame(MasteryBandEnum::INSUFFICIENT_DATA, $insufficientResult['band']);
        $this->assertSame(2, $insufficientResult['evidence_count']);

        // Case 2: Sufficient observations (>= 3) -> Weak (<60), Developing (60–79), Strong (>=80)
        // High scores -> Strong band
        $obs3 = (new MasteryEvidence)->forceFill(['raw_score' => 0.95, 'difficulty_weight' => 1.2, 'recency_weight' => 1.0, 'observation_weight' => 1.0, 'observed_at' => now()]);
        $obs4 = (new MasteryEvidence)->forceFill(['raw_score' => 0.88, 'difficulty_weight' => 1.0, 'recency_weight' => 1.0, 'observation_weight' => 1.0, 'observed_at' => now()]);
        $strongResult = $calcService->calculate(collect([$obs1, $obs2, $obs3, $obs4]));
        $this->assertGreaterThanOrEqual(80.0, $strongResult['score']);
        $this->assertSame(MasteryBandEnum::STRONG, $strongResult['band']);

        // Low scores -> Weak band
        $weakObs1 = (new MasteryEvidence)->forceFill(['raw_score' => 0.3, 'difficulty_weight' => 1.0, 'recency_weight' => 1.0, 'observation_weight' => 1.0, 'observed_at' => now()]);
        $weakObs2 = (new MasteryEvidence)->forceFill(['raw_score' => 0.4, 'difficulty_weight' => 1.0, 'recency_weight' => 1.0, 'observation_weight' => 1.0, 'observed_at' => now()]);
        $weakObs3 = (new MasteryEvidence)->forceFill(['raw_score' => 0.35, 'difficulty_weight' => 1.0, 'recency_weight' => 1.0, 'observation_weight' => 1.0, 'observed_at' => now()]);
        $weakResult = $calcService->calculate(collect([$weakObs1, $weakObs2, $weakObs3]));
        $this->assertLessThan(60.0, $weakResult['score']);
        $this->assertSame(MasteryBandEnum::WEAK, $weakResult['band']);

        // Case 3: Threshold reclassification without recomputing raw scores
        // If diploma standard shifts threshold from 80 to 85, a score of 82 reclassifies from Strong to Developing
        $scoreValue = 82.0;
        $standardBand = $calcService->resolveBand($scoreValue, 5, 60.0, 80.0);
        $reclassifiedBand = $calcService->resolveBand($scoreValue, 5, 60.0, 85.0);
        $this->assertSame(MasteryBandEnum::STRONG, $standardBand);
        $this->assertSame(MasteryBandEnum::DEVELOPING, $reclassifiedBand);
    }

    // =========================================================================
    // 7. MST-US-036 / MST-50: MASTERY PROPAGATION SLA, DIAGNOSTICS & SCOPED VIEWS
    // =========================================================================

    public function test_mastery_propagation_sla_smart_group_trigger_and_scoped_views(): void
    {
        [$studentUser1, $student1] = $this->createStudentUser();
        [$studentUser2, $student2] = $this->createStudentUser();
        $instructor1 = $this->createInstructorUser();
        $instructor2 = $this->createInstructorUser();

        $diploma = Diploma::query()->create(['crm_external_id' => 'DIP-SLA-' . uniqid(), 'name' => 'Computer Science', 'is_active' => true]);
        $course = Course::query()->create(['diploma_id' => $diploma->id, 'crm_external_id' => 'CRS-SLA-' . uniqid(), 'name' => 'Databases', 'is_active' => true]);
        $crmGroup1 = CrmGroup::query()->create(['course_id' => $course->id, 'crm_external_id' => 'GRP-SLA-1', 'name' => 'Cohort 1', 'is_active' => true]);
        $crmGroup2 = CrmGroup::query()->create(['course_id' => $course->id, 'crm_external_id' => 'GRP-SLA-2', 'name' => 'Cohort 2', 'is_active' => true]);

        Enrolment::query()->create(['student_id' => $student1->id, 'crm_group_id' => $crmGroup1->id, 'crm_external_id' => 'ENR-SLA-1', 'status' => 'enrolled']);
        Enrolment::query()->create(['student_id' => $student2->id, 'crm_group_id' => $crmGroup2->id, 'crm_external_id' => 'ENR-SLA-2', 'status' => 'enrolled']);

        InstructorScope::query()->create(['instructor_id' => $instructor1->id, 'course_id' => $course->id, 'crm_group_id' => $crmGroup1->id]);
        InstructorScope::query()->create(['instructor_id' => $instructor2->id, 'course_id' => $course->id, 'crm_group_id' => $crmGroup2->id]);

        $topic = Topic::query()->create(['crm_external_id' => 'TOP-SLA-' . uniqid(), 'name' => 'SQL Query Optimization', 'is_active' => true]);

        // Create Smart Group tracking mastery in this topic
        $smartGroup = app(CreateSmartGroup::class)->handle([
            'name' => 'Advanced SQL Group',
            'purpose' => 'For students mastering SQL',
        ], [
            'operator' => SmartGroupLogicalOperatorEnum::AND->value,
            'conditions' => [
                [
                    'field' => SmartGroupConditionFieldEnum::TOPIC_MASTERY->value,
                    'topic_id' => $topic->id,
                    'operator' => SmartGroupConditionOperatorEnum::GREATER_THAN_OR_EQUAL->value,
                    'value' => 80,
                ],
            ],
        ]);
        $smartGroup->update(['status' => GroupStatus::ACTIVE->value]);

        // Step 1: Create Evidence and dispatch event chain
        $startTime = microtime(true);

        for ($i = 0; $i < 4; $i++) {
            MasteryEvidence::query()->create([
                'student_id' => $student1->id,
                'topic_id' => $topic->id,
                'raw_score' => 90.0,
                'difficulty_weight' => 1.0,
                'recency_weight' => 1.0,
                'observation_weight' => 1.0,
                'contribution_weight' => 1.0,
                'observed_at' => now(),
            ]);
        }

        $latestEvidence = MasteryEvidence::query()->where('student_id', $student1->id)->latest()->first();

        // Run listener: Evidence -> Recalculate Mastery -> Mastery Score Changed -> Smart Group Re-evaluation
        app(RecalculateStudentMastery::class)->handle(new MasteryEvidenceChanged($latestEvidence));

        $propagationDuration = microtime(true) - $startTime;
        $this->assertLessThanOrEqual(30.0, $propagationDuration, "Mastery propagation SLA violated: took {$propagationDuration}s (limit: 30s).");

        // Verify mastery score is updated
        $student1Score = MasteryScore::query()->where('student_id', $student1->id)->where('topic_id', $topic->id)->first();
        $this->assertNotNull($student1Score);
        $this->assertGreaterThanOrEqual(80.0, (float) $student1Score->score);

        // Verify Smart Group auto-membership update
        $groupMembers = $smartGroup->fresh()->smartGroupMemberships()->pluck('student_id')->all();
        $this->assertContains($student1->id, $groupMembers);

        // Step 2: Student Scoped View & Explainability
        Sanctum::actingAs($studentUser1, ['*']);
        $respExplain1 = $this->getJson("/api/student/mastery/{$topic->id}/explanation");
        $respExplain1->assertOk()
            ->assertJsonPath('data.topic.id', $topic->id)
            ->assertJsonPath('data.band', 'strong')
            ->assertJsonCount(4, 'data.evidence');
        $this->assertNotEmpty($respExplain1->json('data.summary'));

        // Student 2 has zero evidence -> receives empty summary
        Sanctum::actingAs($studentUser2, ['*']);
        $respExplain2 = $this->getJson("/api/student/mastery/{$topic->id}/explanation");
        $respExplain2->assertOk()
            ->assertJsonPath('data.score', null);

        // Step 3: Instructor Scoped Weakness Map
        // Student 1 has strong mastery; let's record weak mastery for Student 2
        MasteryScore::query()->create([
            'student_id' => $student2->id,
            'topic_id' => $topic->id,
            'score' => 45.0,
            'band' => 'weak',
            'confidence' => 0.5,
            'evidence_count' => 2,
            'calculated_at' => now(),
        ]);

        // Instructor 1 only has delivery scope over Cohort 1 (Student 1), so weak Student 2 is NOT returned
        Sanctum::actingAs($instructor1, ['*']);
        $respInst1 = $this->getJson('/api/instructor/mastery/weakness-map?threshold=60');
        $respInst1->assertOk();
        $dataInst1 = $respInst1->json('data');
        $studentsInScope1 = collect($dataInst1[$topic->id] ?? [])->pluck('student_id')->all();
        $this->assertNotContains($student2->id, $studentsInScope1);

        // Instructor 2 has delivery scope over Cohort 2 (Student 2), so weak Student 2 IS returned
        Sanctum::actingAs($instructor2, ['*']);
        $respInst2 = $this->getJson('/api/instructor/mastery/weakness-map?threshold=60');
        $respInst2->assertOk();
        $dataInst2 = $respInst2->json('data');
        $this->assertArrayHasKey($topic->id, $dataInst2);
        $studentsInScope2 = collect($dataInst2[$topic->id] ?? [])->pluck('student_id')->all();
        $this->assertContains($student2->id, $studentsInScope2);
    }
}
