<?php

namespace Tests\Feature;

use App\Enums\AssessmentStatus;
use App\Enums\AssessmentType;
use App\Enums\AttemptState;
use App\Enums\QuestionDifficulty;
use App\Enums\QuestionStatus;
use App\Enums\QuestionType;
use App\Enums\RoleEnum;
use App\Models\AcademicNode;
use App\Models\Assessment;
use App\Models\AssessmentBlueprint;
use App\Models\AssessmentBlueprintRow;
use App\Models\AssessmentBlueprintTypeCount;
use App\Models\AssessmentForm;
use App\Models\AssessmentFormQuestion;
use App\Models\Attempt;
use App\Models\AttemptAnswer;
use App\Models\AuditEvent;
use App\Models\MfaChallenge;
use App\Models\Question;
use App\Models\Student;
use App\Models\Topic;
use App\Models\User;
use App\Services\Assessment\DeterministicAssemblyService;
use App\Services\Security\TotpService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use ReflectionMethod;
use Tests\TestCase;

class Sprint2FullJourneyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, RoleSeeder::class, RolePermissionSeeder::class]);
    }

    // =========================================================================
    // 1. MST-US-009: PRIVILEGED MFA + AUDIT LOGGING
    // =========================================================================

    public function test_privileged_mfa_flow_for_academic_and_system_administrators(): void
    {
        config(['mastery.mfa_demo' => false]);
        $totp = app(TotpService::class);
        $codeMethod = new ReflectionMethod(TotpService::class, 'code');
        $codeMethod->setAccessible(true);

        foreach ([RoleEnum::ACADEMIC_ADMINISTRATOR, RoleEnum::SYSTEM_ADMINISTRATOR] as $role) {
            $user = User::factory()->create([
                'email' => 'admin_mfa_'.strtolower(str_replace(' ', '_', $role->value)).'@amit.learning',
                'password' => Hash::make('Secret123!'),
            ]);
            $user->assignRole($role->value);

            // Step 1: Password login triggers MFA challenge
            $loginRes = $this->postJson('/api/auth/login', [
                'email' => $user->email,
                'password' => 'Secret123!',
            ]);

            $loginRes->assertStatus(202);
            $loginRes->assertJsonPath('mfa_required', true);
            $this->assertNull($loginRes->json('token'));
            $this->assertNull($loginRes->json('access_token'));
            $challengeId = $loginRes->json('challenge_id');
            $this->assertNotNull($challengeId);

            // Verify Audit record for mfa_required
            $this->assertDatabaseHas('audit_events', [
                'user_id' => $user->id,
                'event_type' => 'authentication',
                'action' => 'password_login',
                'outcome' => 'mfa_required',
            ]);

            // Step 2: Invalid TOTP code is rejected
            $failRes = $this->postJson('/api/auth/mfa/verify', [
                'challenge_id' => $challengeId,
                'code' => '999999',
            ]);
            $failRes->assertStatus(422);

            $this->assertDatabaseHas('audit_events', [
                'user_id' => $user->id,
                'event_type' => 'authentication',
                'action' => 'mfa_challenge',
                'outcome' => 'failed',
            ]);

            // Step 3: Valid TOTP code succeeds and issues tokens
            $secret = $user->fresh()->mfa_secret;
            $this->assertNotEmpty($secret);
            $validCode = $codeMethod->invoke($totp, $secret, intdiv(time(), 30));

            $verifyRes = $this->postJson('/api/auth/mfa/verify', [
                'challenge_id' => $challengeId,
                'code' => $validCode,
            ]);

            $verifyRes->assertOk();
            $this->assertNotNull($verifyRes->json('token'));
            $this->assertNotNull($verifyRes->json('access_token'));
            $this->assertNotNull($verifyRes->json('refresh_token'));

            $this->assertDatabaseHas('audit_events', [
                'user_id' => $user->id,
                'event_type' => 'authentication',
                'action' => 'mfa_challenge',
                'outcome' => 'success',
            ]);

            // Step 4: Replaying the consumed challenge fails
            $replayRes = $this->postJson('/api/auth/mfa/verify', [
                'challenge_id' => $challengeId,
                'code' => $validCode,
            ]);
            $replayRes->assertStatus(422);

            // Step 5: Verify mfa_secret is encrypted at rest and not leaked
            $rawDbRow = \Illuminate\Support\Facades\DB::table('users')->where('id', $user->id)->first();
            $this->assertNotSame($secret, $rawDbRow->mfa_secret);
            $userResource = (new \App\Http\Resources\UserResource($user->fresh()))->toArray(request());
            $this->assertArrayNotHasKey('mfa_secret', $userResource);
            $this->assertArrayNotHasKey('password', $userResource);
        }
    }

    public function test_expired_mfa_challenge_is_rejected(): void
    {
        $user = User::factory()->create([
            'email' => 'expired_mfa@amit.learning',
            'password' => Hash::make('Secret123!'),
        ]);
        $user->assignRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value);

        $loginRes = $this->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => 'Secret123!',
        ])->assertStatus(202);

        $challengeId = $loginRes->json('challenge_id');

        // Expire challenge
        MfaChallenge::query()->where('id', $challengeId)->update([
            'expires_at' => now()->subMinutes(10),
        ]);

        $this->postJson('/api/auth/mfa/verify', [
            'challenge_id' => $challengeId,
            'code' => '123456',
        ])->assertStatus(422);

        $this->assertDatabaseHas('audit_events', [
            'event_type' => 'authentication',
            'action' => 'mfa_challenge',
            'outcome' => 'expired',
        ]);
    }

    public function test_non_privileged_roles_do_not_require_mfa(): void
    {
        foreach ([RoleEnum::STUDENT, RoleEnum::INSTRUCTOR, RoleEnum::CONTENT_REVIEWER] as $role) {
            $user = User::factory()->create([
                'email' => 'direct_'.strtolower(str_replace(' ', '_', $role->value)).'@amit.learning',
                'password' => Hash::make('Secret123!'),
            ]);
            $user->assignRole($role->value);

            $res = $this->postJson('/api/auth/login', [
                'email' => $user->email,
                'password' => 'Secret123!',
            ]);

            $res->assertOk();
            $this->assertNotNull($res->json('token'));
            $this->assertNull($res->json('mfa_required'));
        }
    }

    public function test_authorization_denied_creates_audit_event(): void
    {
        $studentUser = User::factory()->create();
        $studentUser->assignRole(RoleEnum::STUDENT->value);
        Sanctum::actingAs($studentUser, ['*']);

        // Student tries to access question bank management (forbidden)
        $this->getJson('/api/questions')->assertForbidden();

        $this->assertDatabaseHas('audit_events', [
            'user_id' => $studentUser->id,
            'event_type' => 'authorization_denied',
            'outcome' => 'denied',
        ]);
    }

    // =========================================================================
    // 2. MST-US-017 & MST-US-018: QUESTION BANK, TYPES, PROVENANCE & GOVERNANCE
    // =========================================================================

    public function test_all_six_question_types_creation_and_type_validation(): void
    {
        $instructor = User::factory()->create();
        $instructor->assignRole(RoleEnum::INSTRUCTOR->value);
        Sanctum::actingAs($instructor, ['*']);

        $diploma = AcademicNode::query()->create(['level' => 'diploma', 'title' => 'CompSci', 'status' => 'active']);
        $topic = Topic::query()->create([
            'diploma_node_id' => $diploma->id,
            'name' => 'Data Structures',
            'kind' => Topic::KIND_TOPIC,
            'status' => Topic::STATUS_ACTIVE,
        ]);

        $typePayloads = [
            'single_choice' => [
                'text' => 'What is a stack?',
                'answer' => ['options' => ['LIFO', 'FIFO', 'Random'], 'correct' => 'LIFO'],
            ],
            'multiple_response' => [
                'text' => 'Which are linear structures?',
                'answer' => ['options' => ['Array', 'Stack', 'Tree'], 'correct' => ['Array', 'Stack']],
            ],
            'true_false' => [
                'text' => 'A queue is FIFO.',
                'answer' => ['correct' => true],
            ],
            'short_answer' => [
                'text' => 'Define recursion in one word.',
                'answer' => ['model_answer' => 'Self-reference'],
            ],
            'numeric' => [
                'text' => 'What is 2^8?',
                'answer' => ['correct' => 256],
            ],
            'code' => [
                'text' => 'Write a sum function.',
                'answer' => [
                    'starter_code' => 'function sum($a, $b) {}',
                    'rubric' => 'Must return sum of two numbers.',
                ],
            ],
        ];

        foreach ($typePayloads as $type => $data) {
            $response = $this->postJson('/api/questions', [
                'text' => $data['text'],
                'type' => $type,
                'topic_id' => $topic->id,
                'difficulty' => QuestionDifficulty::MEDIUM->value,
                'marks' => 3.5,
                'language' => 'en',
                'answer' => $data['answer'],
            ]);

            $response->assertCreated();
            $response->assertJsonPath('data.type', $type);
            $response->assertJsonPath('data.source', 'human');
            $response->assertJsonPath('data.status', 'draft');
        }

        $this->assertSame(6, Question::query()->where('created_by', $instructor->id)->count());

        // Negative metadata validation: zero marks, invalid difficulty, missing topic
        $this->postJson('/api/questions', [
            'text' => 'Invalid Question',
            'type' => 'single_choice',
            'topic_id' => $topic->id,
            'difficulty' => 'invalid_diff',
            'marks' => 0,
            'language' => 'en',
            'answer' => ['options' => ['A', 'B'], 'correct' => 'A'],
        ])->assertUnprocessable()->assertJsonValidationErrors(['difficulty', 'marks']);
    }

    public function test_question_provenance_is_immutable_server_side(): void
    {
        $instructor = User::factory()->create();
        $instructor->assignRole(RoleEnum::INSTRUCTOR->value);
        Sanctum::actingAs($instructor, ['*']);

        $topic = Topic::query()->create(['name' => 'Algorithms', 'kind' => Topic::KIND_TOPIC, 'status' => Topic::STATUS_ACTIVE]);

        // Client attempts to supply source=ai during manual create -> prohibited
        $this->postJson('/api/questions', [
            'text' => 'Manual Question',
            'type' => 'true_false',
            'topic_id' => $topic->id,
            'difficulty' => 'easy',
            'marks' => 1,
            'language' => 'en',
            'source' => 'ai',
            'answer' => ['correct' => true],
        ])->assertUnprocessable()->assertJsonValidationErrors('source');

        // Create human question
        $created = $this->postJson('/api/questions', [
            'text' => 'Legit Human Question',
            'type' => 'true_false',
            'topic_id' => $topic->id,
            'difficulty' => 'easy',
            'marks' => 1,
            'language' => 'en',
            'answer' => ['correct' => true],
        ])->assertCreated()->json('data');

        $this->assertSame('human', $created['source']);

        // Attempt update with source tampering -> prohibited
        $this->putJson('/api/questions/'.$created['id'], [
            'text' => 'Updated Text',
            'type' => 'true_false',
            'topic_id' => $topic->id,
            'difficulty' => 'easy',
            'marks' => 1,
            'language' => 'en',
            'source' => 'ai',
            'answer' => ['correct' => true],
        ])->assertUnprocessable()->assertJsonValidationErrors('source');

        $this->assertDatabaseHas('question_bank', [
            'id' => $created['id'],
            'source' => 'human',
        ]);
    }

    public function test_question_governance_workflow_and_graded_eligibility(): void
    {
        $instructor = User::factory()->create();
        $instructor->assignRole(RoleEnum::INSTRUCTOR->value);

        $reviewer = User::factory()->create();
        $reviewer->assignRole(RoleEnum::CONTENT_REVIEWER->value);

        $academic = User::factory()->create();
        $academic->assignRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value);

        $sysAdmin = User::factory()->create();
        $sysAdmin->assignRole(RoleEnum::SYSTEM_ADMINISTRATOR->value);

        $topic = Topic::query()->create(['name' => 'Databases', 'kind' => Topic::KIND_TOPIC, 'status' => Topic::STATUS_ACTIVE]);

        // 1. Instructor creates Draft
        Sanctum::actingAs($instructor, ['*']);
        $qId = $this->postJson('/api/questions', [
            'text' => 'Explain B-Trees',
            'type' => 'short_answer',
            'topic_id' => $topic->id,
            'difficulty' => 'hard',
            'marks' => 5,
            'language' => 'en',
            'answer' => ['model_answer' => 'Self-balancing tree data structure.'],
        ])->assertCreated()->json('data.id');

        // 2. Instructor submits for review -> in_review
        $this->postJson("/api/questions/{$qId}/submit-review")
            ->assertOk()
            ->assertJsonPath('data.status', 'in_review');

        // 3. Instructor CANNOT approve question (403)
        $this->postJson("/api/questions/{$qId}/review", ['decision' => 'approve'])
            ->assertForbidden();

        // 4. System Administrator CANNOT approve question (403)
        Sanctum::actingAs($sysAdmin, ['*']);
        $this->postJson("/api/questions/{$qId}/review", ['decision' => 'approve'])
            ->assertForbidden();

        // 5. Content Reviewer CAN approve question
        Sanctum::actingAs($reviewer, ['*']);
        $this->postJson("/api/questions/{$qId}/review", ['decision' => 'approve'])
            ->assertOk()
            ->assertJsonPath('data.status', 'approved');

        $question = Question::query()->findOrFail($qId);
        $this->assertSame(QuestionStatus::APPROVED, $question->status);

        // Verify Graded Eligibility: only Approved enters eligibleForGraded
        $draft = Question::query()->create([
            'created_by' => $instructor->id,
            'topic_id' => $topic->id,
            'type' => 'numeric',
            'difficulty' => 'easy',
            'marks' => 1,
            'language' => 'en',
            'source' => 'human',
            'content' => 'Draft Item',
            'correct_answer' => ['correct' => 1],
            'status' => QuestionStatus::DRAFT,
        ]);
        $inReview = Question::query()->create([
            'created_by' => $instructor->id,
            'topic_id' => $topic->id,
            'type' => 'numeric',
            'difficulty' => 'easy',
            'marks' => 1,
            'language' => 'en',
            'source' => 'human',
            'content' => 'In Review Item',
            'correct_answer' => ['correct' => 1],
            'status' => QuestionStatus::IN_REVIEW,
        ]);
        $rejected = Question::query()->create([
            'created_by' => $instructor->id,
            'topic_id' => $topic->id,
            'type' => 'numeric',
            'difficulty' => 'easy',
            'marks' => 1,
            'language' => 'en',
            'source' => 'human',
            'content' => 'Rejected Item',
            'correct_answer' => ['correct' => 1],
            'status' => QuestionStatus::REJECTED,
        ]);
        $retired = Question::query()->create([
            'created_by' => $instructor->id,
            'topic_id' => $topic->id,
            'type' => 'numeric',
            'difficulty' => 'easy',
            'marks' => 1,
            'language' => 'en',
            'source' => 'human',
            'content' => 'Retired Item',
            'correct_answer' => ['correct' => 1],
            'status' => QuestionStatus::RETIRED,
        ]);

        $eligibleIds = Question::query()->eligibleForGraded()->pluck('id')->all();
        $this->assertContains($question->id, $eligibleIds);
        $this->assertNotContains($draft->id, $eligibleIds);
        $this->assertNotContains($inReview->id, $eligibleIds);
        $this->assertNotContains($rejected->id, $eligibleIds);
        $this->assertNotContains($retired->id, $eligibleIds);
    }

    // =========================================================================
    // 3. MST-US-024 & MST-US-025: ASSESSMENT TYPES, BLUEPRINT & EQUIVALENT FORMS
    // =========================================================================

    public function test_assessment_types_blueprint_validation_and_deterministic_assembly(): void
    {
        $academic = User::factory()->create();
        $academic->assignRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value);
        Sanctum::actingAs($academic, ['*']);

        $topic = Topic::query()->create(['name' => 'Networks', 'kind' => Topic::KIND_TOPIC, 'status' => Topic::STATUS_ACTIVE]);

        // 1. Create graded assessment
        $createRes = $this->postJson('/api/assessments', [
            'title' => 'Midterm Exam',
            'type' => AssessmentType::COURSE_EXAM->value,
            'duration_minutes' => 60,
            'form_count' => 2,
            'attempt_limit' => 2,
            'result_selection_rule' => 'highest',
            'result_release_mode' => 'immediate',
            'randomize_item_order' => true,
            'randomize_option_order' => true,
        ]);

        $createRes->assertCreated();
        $assessmentId = $createRes->json('data.id');
        $assessment = Assessment::query()->findOrFail($assessmentId);
        $this->assertTrue($assessment->isGraded());

        // 2. Attempting to publish without complete blueprint fails (422)
        $this->postJson("/api/assessments/{$assessmentId}/publish")
            ->assertStatus(422)
            ->assertJsonPath('success', false);

        // 3. Create complete blueprint
        $blueprint = AssessmentBlueprint::query()->create([
            'assessment_id' => $assessment->id,
            'total_marks' => 10,
            'easy_marks' => 2,
            'medium_marks' => 3,
            'hard_marks' => 5,
        ]);
        AssessmentBlueprintRow::query()->create([
            'blueprint_id' => $blueprint->id,
            'topic_id' => $topic->id,
            'easy_count' => 1,
            'medium_count' => 1,
            'hard_count' => 1,
        ]);
        AssessmentBlueprintTypeCount::query()->create([
            'blueprint_id' => $blueprint->id,
            'question_type' => QuestionType::SINGLE_CHOICE->value,
            'item_count' => 3,
        ]);

        // 4. Seed approved questions in the bank
        $this->createApprovedQuestion($topic, QuestionDifficulty::EASY, QuestionType::SINGLE_CHOICE, 2);
        $this->createApprovedQuestion($topic, QuestionDifficulty::EASY, QuestionType::SINGLE_CHOICE, 2);
        $this->createApprovedQuestion($topic, QuestionDifficulty::MEDIUM, QuestionType::SINGLE_CHOICE, 3);
        $this->createApprovedQuestion($topic, QuestionDifficulty::MEDIUM, QuestionType::SINGLE_CHOICE, 3);
        $this->createApprovedQuestion($topic, QuestionDifficulty::HARD, QuestionType::SINGLE_CHOICE, 5);
        $this->createApprovedQuestion($topic, QuestionDifficulty::HARD, QuestionType::SINGLE_CHOICE, 5);

        // 5. Assemble 2 equivalent forms with fixed seed
        $assembleRes = $this->postJson("/api/assessments/{$assessmentId}/assemble", [
            'audience_key' => 'scope-standard',
            'form_count' => 2,
            'seed' => 12345,
        ]);

        $assembleRes->assertOk();
        $forms = $assembleRes->json('data.forms');
        $this->assertCount(2, $forms);

        // Verify equivalence: both forms have exact same count and total marks
        $formA = AssessmentForm::query()->where('assessment_id', $assessment->id)->where('form_index', 1)->firstOrFail();
        $formB = AssessmentForm::query()->where('assessment_id', $assessment->id)->where('form_index', 2)->firstOrFail();

        $this->assertSame(3, $formA->formQuestions()->count());
        $this->assertSame(3, $formB->formQuestions()->count());
        $this->assertEquals(10.0, (float) $formA->formQuestions()->sum('points'));
        $this->assertEquals(10.0, (float) $formB->formQuestions()->sum('points'));

        // 6. Test determinism: re-assembling with same seed yields existing/identical forms
        $reAssembleRes = $this->postJson("/api/assessments/{$assessmentId}/assemble", [
            'audience_key' => 'scope-standard',
            'form_count' => 2,
            'seed' => 12345,
        ]);
        $reAssembleRes->assertOk();
        $this->assertSame(0, $reAssembleRes->json('data.created'));

        // 7. Publish succeeds now that blueprint is complete and forms are assembled
        $this->postJson("/api/assessments/{$assessmentId}/publish")
            ->assertOk()
            ->assertJsonPath('data.status', 'published');
    }

    public function test_named_bank_gap_when_approved_questions_are_insufficient(): void
    {
        $academic = User::factory()->create();
        $academic->assignRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value);
        Sanctum::actingAs($academic, ['*']);

        $topic = Topic::query()->create(['name' => 'Security', 'kind' => Topic::KIND_TOPIC, 'status' => Topic::STATUS_ACTIVE]);

        $assessment = Assessment::query()->create([
            'title' => 'Security Final',
            'type' => AssessmentType::DIPLOMA_FINAL_EXAM,
            'duration_minutes' => 90,
            'form_count' => 1,
            'created_by' => $academic->id,
            'is_graded' => true,
            'status' => AssessmentStatus::DRAFT,
        ]);

        $blueprint = AssessmentBlueprint::query()->create([
            'assessment_id' => $assessment->id,
            'total_marks' => 10,
        ]);
        AssessmentBlueprintRow::query()->create([
            'blueprint_id' => $blueprint->id,
            'topic_id' => $topic->id,
            'easy_count' => 5,
            'medium_count' => 0,
            'hard_count' => 0,
        ]);
        AssessmentBlueprintTypeCount::query()->create([
            'blueprint_id' => $blueprint->id,
            'question_type' => QuestionType::SINGLE_CHOICE->value,
            'item_count' => 5,
        ]);

        // Only create 2 approved questions (gap = 3)
        $this->createApprovedQuestion($topic, QuestionDifficulty::EASY, QuestionType::SINGLE_CHOICE, 2);
        $this->createApprovedQuestion($topic, QuestionDifficulty::EASY, QuestionType::SINGLE_CHOICE, 2);

        // Create draft / rejected questions (which must NOT be substituted)
        Question::query()->create([
            'created_by' => $academic->id,
            'topic_id' => $topic->id,
            'type' => QuestionType::SINGLE_CHOICE,
            'difficulty' => QuestionDifficulty::EASY,
            'marks' => 2,
            'language' => 'en',
            'source' => 'human',
            'content' => 'Draft Question',
            'correct_answer' => ['correct' => 'A'],
            'status' => QuestionStatus::DRAFT,
        ]);

        $response = $this->postJson("/api/assessments/{$assessment->id}/assemble", [
            'audience_key' => 'scope-sec',
            'form_count' => 1,
            'seed' => 42,
        ]);

        $response->assertStatus(409);
        $response->assertJsonPath('code', 'bank_gap');
        $this->assertFalse($response->json('success'));
    }

    // =========================================================================
    // 4. MST-US-027: SERVER-AUTHORITATIVE ATTEMPT LIFECYCLE
    // =========================================================================

    public function test_attempt_lifecycle_server_timing_answers_resume_expiry_and_tamper_rejection(): void
    {
        // 1. Setup Student and Assessment
        $studentUser = User::factory()->create();
        $studentUser->assignRole(RoleEnum::STUDENT->value);
        $student = $studentUser->resolveStudentProfile();

        $admin = User::factory()->create();
        $admin->assignRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value);

        $topic = Topic::query()->create(['name' => 'Web APIs', 'kind' => Topic::KIND_TOPIC, 'status' => Topic::STATUS_ACTIVE]);
        $q1 = $this->createApprovedQuestion($topic, QuestionDifficulty::EASY, QuestionType::SINGLE_CHOICE, 5);
        $q2 = $this->createApprovedQuestion($topic, QuestionDifficulty::EASY, QuestionType::SINGLE_CHOICE, 5);

        $assessment = Assessment::query()->create([
            'title' => 'Web API Quiz',
            'type' => AssessmentType::SESSION_QUIZ,
            'duration_minutes' => 30,
            'form_count' => 1,
            'attempt_limit' => 2,
            'result_selection_rule' => 'highest',
            'created_by' => $admin->id,
            'is_graded' => true,
            'status' => AssessmentStatus::PUBLISHED,
        ]);

        $scope = \App\Models\AssessmentDeliveryScope::query()->create([
            'assessment_id' => $assessment->id,
            'audience_key' => 'standard',
        ]);
        $form = AssessmentForm::query()->create([
            'assessment_id' => $assessment->id,
            'delivery_scope_id' => $scope->id,
            'version' => 1,
            'form_index' => 1,
        ]);
        $afq1 = AssessmentFormQuestion::query()->create([
            'form_id' => $form->id,
            'question_id' => $q1->id,
            'position' => 1,
            'points' => 5,
            'question_snapshot' => ['content' => $q1->content, 'type' => 'single_choice', 'options' => ['Option A', 'Option B']],
        ]);
        $afq2 = AssessmentFormQuestion::query()->create([
            'form_id' => $form->id,
            'question_id' => $q2->id,
            'position' => 2,
            'points' => 5,
            'question_snapshot' => ['content' => $q2->content, 'type' => 'single_choice', 'options' => ['Option A', 'Option B']],
        ]);

        Sanctum::actingAs($studentUser, ['*']);

        // 2. Start Attempt
        $startRes = $this->postJson("/api/student/assessments/{$assessment->id}/attempts");
        $startRes->assertCreated();
        $attemptId = $startRes->json('data.id');
        $this->assertSame('in_progress', $startRes->json('data.state'));
        $this->assertSame(1, $startRes->json('data.attempt_number'));
        $this->assertNotNull($startRes->json('data.expires_at'));

        // 3. Save Answers & Test Tamper Protection
        $answerRes = $this->postJson("/api/student/attempts/{$attemptId}/answers", [
            'assessment_form_question_id' => $afq1->id,
            'answer' => 'Option A',
            'score' => 100, // Tamper attempt
            'state' => 'submitted', // Tamper attempt
            'expires_at' => now()->addHours(10)->toISOString(), // Tamper attempt
        ]);

        $answerRes->assertOk();
        $this->assertDatabaseHas('attempt_answers', [
            'attempt_id' => $attemptId,
            'assessment_form_question_id' => $afq1->id,
        ]);

        // Verify tampering attempt logged to audit_events
        $this->assertDatabaseHas('audit_events', [
            'user_id' => $studentUser->id,
            'event_type' => 'attempt_tampering',
            'action' => 'attempt.answer.authoritative_fields',
            'outcome' => 'ignored',
        ]);

        // 4. Save answer for item outside assigned form is rejected
        $this->postJson("/api/student/attempts/{$attemptId}/answers", [
            'assessment_form_question_id' => '00000000-0000-0000-0000-000000000000',
            'answer' => 'Option A',
        ])->assertStatus(422);

        // 5. Disconnect / Resume: GET /api/student/attempts/{id} returns the same in-progress attempt with answers
        $showRes = $this->getJson("/api/student/attempts/{$attemptId}");
        $showRes->assertOk();
        $this->assertSame($attemptId, $showRes->json('data.id'));
        $this->assertSame('in_progress', $showRes->json('data.state'));
        $this->assertCount(1, $showRes->json('data.answers'));

        // 6. Server-side Expiry: Simulate time passing past expires_at
        $attempt = Attempt::query()->findOrFail($attemptId);
        $attempt->update(['expires_at' => now()->subMinute()]);

        // Accessing attempt or answering after expiry auto-submits it
        $expiredShow = $this->getJson("/api/student/attempts/{$attemptId}");
        $expiredShow->assertOk();
        $this->assertSame('auto_submitted', $expiredShow->json('data.state'));

        // Saving answers on auto-submitted attempt fails (422)
        $this->postJson("/api/student/attempts/{$attemptId}/answers", [
            'assessment_form_question_id' => $afq2->id,
            'answer' => 'Option B',
        ])->assertStatus(422);

        // 7. Start Second Attempt (Attempt 2 of 2)
        $attempt2Res = $this->postJson("/api/student/assessments/{$assessment->id}/attempts");
        $attempt2Res->assertCreated();
        $attempt2Id = $attempt2Res->json('data.id');
        $this->assertSame(2, $attempt2Res->json('data.attempt_number'));

        // Submit Attempt 2
        $this->postJson("/api/student/attempts/{$attempt2Id}/submit")->assertOk();

        // 8. Attempt Limit Enforcement: 3rd attempt is rejected
        $limitRes = $this->postJson("/api/student/assessments/{$assessment->id}/attempts");
        $limitRes->assertStatus(422);
    }

    private function createApprovedQuestion(Topic $topic, QuestionDifficulty $difficulty, QuestionType $type, float $marks): Question
    {
        $admin = User::factory()->create();
        $admin->assignRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value);

        return Question::query()->create([
            'created_by' => $admin->id,
            'topic_id' => $topic->id,
            'type' => $type,
            'difficulty' => $difficulty,
            'marks' => $marks,
            'default_points' => $marks,
            'language' => 'en',
            'source' => 'human',
            'content' => "Question {$difficulty->value} for {$topic->name}",
            'options' => ['Option A', 'Option B'],
            'correct_answer' => ['correct' => 'Option A'],
            'status' => QuestionStatus::APPROVED,
            'reviewed_by' => $admin->id,
            'reviewed_at' => now(),
        ]);
    }
}
