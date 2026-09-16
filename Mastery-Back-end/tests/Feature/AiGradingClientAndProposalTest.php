<?php

namespace Tests\Feature;

use App\Actions\Grading\CreateGradeProposal;
use App\Contracts\AI\AiGradingClientInterface;
use App\Contracts\Repositories\GradeProposalRepositoryInterface;
use App\Enums\GradeProposalStatus;
use App\Enums\GradingSource;
use App\Enums\GradingStatus;
use App\Enums\RoleEnum;
use App\Models\Assessment;
use App\Models\AssessmentForm;
use App\Models\AssessmentFormQuestion;
use App\Models\Attempt;
use App\Models\AttemptAnswer;
use App\Models\GradeProposal;
use App\Models\Question;
use App\Models\Student;
use App\Models\Topic;
use App\Models\User;
use App\Services\AI\HttpAiGradingClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * AI-assisted grading integration. Covers the approved contract end to end
 * at the unit/action level (not through the full submit pipeline — see
 * AiGradingEligibilityAndJobTest for that): exact request mapping,
 * response validation (§9 A-D of the approved contract), GradeProposal
 * creation/mapping, idempotency, and authorization scope.
 */
class AiGradingClientAndProposalTest extends TestCase
{
    use \Illuminate\Foundation\Testing\RefreshDatabase;

    private function useHttpClient(): void
    {
        config([
            'ai_grading.enabled' => true,
            'ai_grading.client' => 'http',
            'ai_grading.base_url' => 'http://ai-grading.test',
            'ai_grading.endpoint' => '/grade',
        ]);
        $this->app->bind(AiGradingClientInterface::class, HttpAiGradingClient::class);
    }

    /**
     * @param  bool  $withAiQuestionId  Whether the created Question has a
     *   Question Bank origin (ai_question_id set) — true by default since
     *   most tests in this file exercise the AI-eligible path. Pass false to
     *   simulate a human-authored question with no AI Question Bank origin
     *   at all (ai_question_id stays null), the fail-closed scenario.
     * @return array{0: Assessment, 1: Question, 2: AssessmentForm, 3: AssessmentFormQuestion}
     */
    private function assessmentWithQuestion(string $type, float $points, array $correctAnswer = [], array $snapshotOverrides = [], float $questionBankMark = 999, bool $withAiQuestionId = true): array
    {
        $creator = User::factory()->create();
        $assessment = Assessment::query()->create([
            'created_by' => $creator->id,
            'title' => 'AI Grading Exam',
            'type' => 'course_exam',
            'status' => 'published',
            'is_graded' => true,
            'attempt_limit' => 1,
            'duration_minutes' => 30,
        ]);
        $topic = Topic::query()->create(['name' => 'AI Grading Topic '.uniqid(), 'is_active' => true]);
        $question = Question::query()->create([
            'created_by' => $creator->id,
            'topic_id' => $topic->id,
            'source' => 'human_authored',
            'status' => 'approved',
            'difficulty' => 'easy',
            // Deliberately different from the form-specific points below —
            // the request mapping test proves this legacy QB-level mark is
            // NEVER what gets sent to the AI service.
            'mark' => $questionBankMark,
            'language' => 'en',
            'type' => $type,
            'content' => 'AI grading question',
            'options' => null,
            'correct_answer' => $correctAnswer,
            // The AI-side id (question_bank.id) — deliberately a DIFFERENT
            // uuid from $question->id (Laravel's own local id), so any test
            // that accidentally sent/expected the local id instead would
            // fail loudly rather than silently passing by coincidence.
            'ai_question_id' => $withAiQuestionId ? (string) Str::uuid() : null,
        ]);
        $form = AssessmentForm::query()->create([
            'assessment_id' => $assessment->id,
            'form_index' => 1,
            'version' => '1',
            'deterministic_seed' => 'ai-grading-'.uniqid(),
        ]);
        $formQuestion = $form->formQuestions()->create([
            'question_id' => $question->id,
            'position' => 1,
            'question_snapshot' => array_merge([
                'type' => $type,
                'content' => 'AI grading question',
                'answer_key' => $correctAnswer,
                'marks' => $points,
            ], $snapshotOverrides),
            'points' => $points,
        ]);

        return [$assessment, $question, $form, $formQuestion];
    }

    private function reviewRequiredAnswer(Assessment $assessment, AssessmentForm $form, AssessmentFormQuestion $formQuestion, array $studentAnswer): AttemptAnswer
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::STUDENT->value);
        $student = Student::query()->create([
            'user_id' => $user->id,
            'external_id' => 'AI-GRADING-'.$user->id,
            'full_name' => 'AI Grading Student',
            'status' => 'active',
        ]);

        $attempt = Attempt::query()->create([
            'assessment_id' => $assessment->id,
            'form_id' => $form->id,
            'assessment_form_id' => $form->id,
            'student_id' => $student->id,
            'attempt_number' => 1,
            'state' => 'submitted',
            'started_at' => now()->subMinutes(10),
            'submitted_at' => now(),
        ]);

        return AttemptAnswer::query()->create([
            'attempt_id' => $attempt->id,
            'assessment_form_question_id' => $formQuestion->id,
            'answer' => $studentAnswer,
            'grading_status' => GradingStatus::REVIEW_REQUIRED,
        ]);
    }

    private function instructorWithFullScope(): User
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value);

        return $user;
    }

    private function instructorWithNoScope(): User
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::INSTRUCTOR->value);

        return $user;
    }

    // --- Request mapping -----------------------------------------------

    public function test_request_uses_the_ai_question_id_not_the_local_laravel_question_id(): void
    {
        $this->useHttpClient();
        [$assessment, $question, $form, $formQuestion] = $this->assessmentWithQuestion('open_response', 7.0, [], [], questionBankMark: 999);
        $answer = $this->reviewRequiredAnswer($assessment, $form, $formQuestion, ['My explanation text']);

        // Sanity: the fixture actually gives the question two DIFFERENT ids
        // — otherwise this test could pass for the wrong reason.
        $this->assertNotSame($question->id, $question->ai_question_id);

        Http::fake([
            'ai-grading.test/*' => Http::response([
                'question_id' => $question->ai_question_id,
                'grade' => 5,
                'max_mark' => 7,
                'why' => 'Reasonable explanation.',
            ]),
        ]);

        app(HttpAiGradingClient::class)->proposeGrade($answer->fresh());

        Http::assertSent(function ($request) use ($question) {
            return $request->url() === 'http://ai-grading.test/grade'
                && $request['question_id'] === $question->ai_question_id
                && $request['question_id'] !== $question->id
                && $request['student_answer'] === 'My explanation text'
                // mark is the form-specific assessment_form_questions.points
                // (7.0) — never Question Bank-level `mark` (999).
                && (float) $request['mark'] === 7.0;
        });
    }

    // --- Response validation (approved contract §9) ---------------------

    public function test_valid_response_returns_a_mapped_proposal_payload(): void
    {
        $this->useHttpClient();
        [$assessment, $question, $form, $formQuestion] = $this->assessmentWithQuestion('open_response', 10.0);
        $answer = $this->reviewRequiredAnswer($assessment, $form, $formQuestion, ['Answer text']);

        Http::fake([
            'ai-grading.test/*' => Http::response([
                'question_id' => $question->ai_question_id,
                'grade' => 8,
                'max_mark' => 10,
                'why' => 'Covers the key points.',
            ]),
        ]);

        $result = app(HttpAiGradingClient::class)->proposeGrade($answer->fresh());

        $this->assertNotNull($result);
        $this->assertSame(8.0, $result['proposed_marks']);
        $this->assertNull($result['confidence']);
        $this->assertSame('Covers the key points.', $result['justification']);
    }

    public function test_question_id_mismatch_is_rejected(): void
    {
        $this->useHttpClient();
        [$assessment, $question, $form, $formQuestion] = $this->assessmentWithQuestion('open_response', 10.0);
        $answer = $this->reviewRequiredAnswer($assessment, $form, $formQuestion, ['Answer text']);

        Http::fake([
            'ai-grading.test/*' => Http::response([
                'question_id' => 'not-the-right-id',
                'grade' => 8,
                'max_mark' => 10,
                'why' => 'Covers the key points.',
            ]),
        ]);

        $this->assertNull(app(HttpAiGradingClient::class)->proposeGrade($answer->fresh()));
    }

    /**
     * The AI service only ever knows/echoes its own question_bank.id
     * (Question.ai_question_id). A response carrying Laravel's LOCAL
     * questions.id instead must be rejected as a mismatch exactly like any
     * other wrong id — proves validation compares against the outbound
     * ai_question_id, never the local Laravel id.
     */
    public function test_response_containing_the_local_laravel_question_id_instead_of_the_ai_question_id_is_rejected(): void
    {
        $this->useHttpClient();
        [$assessment, $question, $form, $formQuestion] = $this->assessmentWithQuestion('open_response', 10.0);
        $answer = $this->reviewRequiredAnswer($assessment, $form, $formQuestion, ['Answer text']);

        Http::fake([
            'ai-grading.test/*' => Http::response([
                // Wrong on purpose: this is Laravel's LOCAL id, not the
                // ai_question_id the request actually carried.
                'question_id' => $question->id,
                'grade' => 8,
                'max_mark' => 10,
                'why' => 'Covers the key points.',
            ]),
        ]);

        $this->assertNull(app(HttpAiGradingClient::class)->proposeGrade($answer->fresh()));
        $this->assertDatabaseCount('grade_proposals', 0);
    }

    public function test_grade_below_zero_is_rejected(): void
    {
        $this->useHttpClient();
        [$assessment, $question, $form, $formQuestion] = $this->assessmentWithQuestion('open_response', 10.0);
        $answer = $this->reviewRequiredAnswer($assessment, $form, $formQuestion, ['Answer text']);

        Http::fake([
            'ai-grading.test/*' => Http::response([
                'question_id' => $question->ai_question_id,
                'grade' => -1,
                'max_mark' => 10,
                'why' => 'Bad grade.',
            ]),
        ]);

        $this->assertNull(app(HttpAiGradingClient::class)->proposeGrade($answer->fresh()));
    }

    public function test_grade_above_form_specific_points_is_rejected(): void
    {
        $this->useHttpClient();
        [$assessment, $question, $form, $formQuestion] = $this->assessmentWithQuestion('open_response', 10.0);
        $answer = $this->reviewRequiredAnswer($assessment, $form, $formQuestion, ['Answer text']);

        Http::fake([
            'ai-grading.test/*' => Http::response([
                'question_id' => $question->ai_question_id,
                'grade' => 11,
                'max_mark' => 10,
                'why' => 'Too generous.',
            ]),
        ]);

        $this->assertNull(app(HttpAiGradingClient::class)->proposeGrade($answer->fresh()));
    }

    public function test_max_mark_mismatch_against_authoritative_points_is_rejected(): void
    {
        $this->useHttpClient();
        [$assessment, $question, $form, $formQuestion] = $this->assessmentWithQuestion('open_response', 10.0);
        $answer = $this->reviewRequiredAnswer($assessment, $form, $formQuestion, ['Answer text']);

        Http::fake([
            'ai-grading.test/*' => Http::response([
                'question_id' => $question->ai_question_id,
                'grade' => 8,
                // Deliberately wrong — assessment_form_questions.points is 10.
                'max_mark' => 20,
                'why' => 'Mismatched max mark.',
            ]),
        ]);

        $this->assertNull(app(HttpAiGradingClient::class)->proposeGrade($answer->fresh()));
    }

    public function test_missing_why_is_rejected(): void
    {
        $this->useHttpClient();
        [$assessment, $question, $form, $formQuestion] = $this->assessmentWithQuestion('open_response', 10.0);
        $answer = $this->reviewRequiredAnswer($assessment, $form, $formQuestion, ['Answer text']);

        Http::fake([
            'ai-grading.test/*' => Http::response([
                'question_id' => $question->ai_question_id,
                'grade' => 8,
                'max_mark' => 10,
            ]),
        ]);

        $this->assertNull(app(HttpAiGradingClient::class)->proposeGrade($answer->fresh()));
    }

    public function test_blank_why_is_rejected(): void
    {
        $this->useHttpClient();
        [$assessment, $question, $form, $formQuestion] = $this->assessmentWithQuestion('open_response', 10.0);
        $answer = $this->reviewRequiredAnswer($assessment, $form, $formQuestion, ['Answer text']);

        Http::fake([
            'ai-grading.test/*' => Http::response([
                'question_id' => $question->ai_question_id,
                'grade' => 8,
                'max_mark' => 10,
                'why' => '   ',
            ]),
        ]);

        $this->assertNull(app(HttpAiGradingClient::class)->proposeGrade($answer->fresh()));
    }

    public function test_malformed_non_json_object_response_is_rejected(): void
    {
        $this->useHttpClient();
        [$assessment, $question, $form, $formQuestion] = $this->assessmentWithQuestion('open_response', 10.0);
        $answer = $this->reviewRequiredAnswer($assessment, $form, $formQuestion, ['Answer text']);

        Http::fake([
            'ai-grading.test/*' => Http::response('not-json-at-all', 200, ['Content-Type' => 'text/plain']),
        ]);

        $this->assertNull(app(HttpAiGradingClient::class)->proposeGrade($answer->fresh()));
    }

    public function test_non_2xx_response_leaves_answer_untouched(): void
    {
        $this->useHttpClient();
        [$assessment, $question, $form, $formQuestion] = $this->assessmentWithQuestion('open_response', 10.0);
        $answer = $this->reviewRequiredAnswer($assessment, $form, $formQuestion, ['Answer text']);

        Http::fake(['ai-grading.test/*' => Http::response(['error' => 'internal'], 500)]);

        $this->assertNull(app(HttpAiGradingClient::class)->proposeGrade($answer->fresh()));
        $this->assertSame(GradingStatus::REVIEW_REQUIRED, $answer->fresh()->grading_status);
        $this->assertDatabaseCount('grade_proposals', 0);
    }

    public function test_connection_timeout_leaves_answer_review_required_with_no_proposal(): void
    {
        $this->useHttpClient();
        [$assessment, $question, $form, $formQuestion] = $this->assessmentWithQuestion('open_response', 10.0);
        $answer = $this->reviewRequiredAnswer($assessment, $form, $formQuestion, ['Answer text']);

        Http::fake(function () {
            throw new ConnectionException('Connection timed out');
        });

        $this->assertNull(app(HttpAiGradingClient::class)->proposeGrade($answer->fresh()));
        $this->assertSame(GradingStatus::REVIEW_REQUIRED, $answer->fresh()->grading_status);
        $this->assertDatabaseCount('grade_proposals', 0);
    }

    /**
     * A question never imported from the AI Question Bank has no
     * ai_question_id at all (nullable column — see migration
     * 2026_09_10_000002_add_ai_question_id_to_questions_table). Sending the
     * request anyway would 404 against the AI service (the root cause this
     * fix addresses) — the client must fail closed BEFORE making any HTTP
     * call: no request sent, no proposal created, no exception thrown, and
     * the answer stays exactly as it was (available for manual grading).
     */
    public function test_missing_ai_question_id_fails_closed_with_no_request_and_no_proposal(): void
    {
        $this->useHttpClient();
        [$assessment, $question, $form, $formQuestion] = $this->assessmentWithQuestion('open_response', 10.0, withAiQuestionId: false);
        $answer = $this->reviewRequiredAnswer($assessment, $form, $formQuestion, ['Answer text']);
        $this->assertNull($question->fresh()->ai_question_id);

        Http::fake(); // any request at all is a failure of this test

        $result = app(HttpAiGradingClient::class)->proposeGrade($answer->fresh());

        $this->assertNull($result);
        Http::assertNothingSent();
        $this->assertDatabaseCount('grade_proposals', 0);
        $this->assertSame(GradingStatus::REVIEW_REQUIRED, $answer->fresh()->grading_status);
    }

    /** Same fail-closed guarantee reached through the full CreateGradeProposal action, not just the client directly. */
    public function test_create_grade_proposal_creates_nothing_when_question_has_no_ai_question_id(): void
    {
        $this->useHttpClient();
        [$assessment, $question, $form, $formQuestion] = $this->assessmentWithQuestion('open_response', 10.0, withAiQuestionId: false);
        $answer = $this->reviewRequiredAnswer($assessment, $form, $formQuestion, ['Answer text']);

        $this->assertNull(app(CreateGradeProposal::class)->handle($answer->fresh()));
        $this->assertDatabaseCount('grade_proposals', 0);
        $this->assertSame(GradingStatus::REVIEW_REQUIRED, $answer->fresh()->grading_status);
    }

    // --- CreateGradeProposal: mapping + confidence-nullable --------------

    public function test_create_grade_proposal_persists_pending_proposal_with_null_confidence(): void
    {
        [$assessment, $question, $form, $formQuestion] = $this->assessmentWithQuestion('open_response', 10.0);
        $answer = $this->reviewRequiredAnswer($assessment, $form, $formQuestion, ['Answer text']);

        $stub = new class implements AiGradingClientInterface {
            public function proposeGrade(AttemptAnswer $answer): ?array
            {
                return ['proposed_marks' => 6.0, 'confidence' => null, 'justification' => 'Solid answer.', 'model_version' => null];
            }
        };
        $this->app->instance(AiGradingClientInterface::class, $stub);

        $proposal = app(CreateGradeProposal::class)->handle($answer->fresh());

        $this->assertInstanceOf(GradeProposal::class, $proposal);
        $this->assertSame(GradeProposalStatus::PENDING, $proposal->status);
        $this->assertNull($proposal->confidence);
        $this->assertSame('Solid answer.', $proposal->justification);
        $this->assertSame('6.00', (string) $proposal->proposed_marks);
    }

    public function test_ai_client_declining_creates_no_proposal(): void
    {
        [$assessment, $question, $form, $formQuestion] = $this->assessmentWithQuestion('open_response', 10.0);
        $answer = $this->reviewRequiredAnswer($assessment, $form, $formQuestion, ['Answer text']);

        $stub = new class implements AiGradingClientInterface {
            public function proposeGrade(AttemptAnswer $answer): ?array
            {
                return null;
            }
        };
        $this->app->instance(AiGradingClientInterface::class, $stub);

        $this->assertNull(app(CreateGradeProposal::class)->handle($answer->fresh()));
        $this->assertDatabaseCount('grade_proposals', 0);
    }

    // --- Idempotency -----------------------------------------------------

    public function test_retry_does_not_create_a_duplicate_pending_proposal(): void
    {
        [$assessment, $question, $form, $formQuestion] = $this->assessmentWithQuestion('open_response', 10.0);
        $answer = $this->reviewRequiredAnswer($assessment, $form, $formQuestion, ['Answer text']);

        $stub = new class implements AiGradingClientInterface {
            public function proposeGrade(AttemptAnswer $answer): ?array
            {
                return ['proposed_marks' => 6.0, 'confidence' => null, 'justification' => 'Solid answer.', 'model_version' => null];
            }
        };
        $this->app->instance(AiGradingClientInterface::class, $stub);

        app(CreateGradeProposal::class)->handle($answer->fresh());
        app(CreateGradeProposal::class)->handle($answer->fresh());

        $this->assertDatabaseCount('grade_proposals', 1);
    }

    public function test_already_pending_proposal_skips_another_ai_call_and_insert(): void
    {
        [$assessment, $question, $form, $formQuestion] = $this->assessmentWithQuestion('open_response', 10.0);
        $answer = $this->reviewRequiredAnswer($assessment, $form, $formQuestion, ['Answer text']);

        GradeProposal::query()->create([
            'attempt_answer_id' => $answer->id,
            'proposed_marks' => 5.0,
            'confidence' => null,
            'justification' => 'Existing proposal.',
            'model_version' => null,
            'status' => GradeProposalStatus::PENDING,
        ]);

        $calls = 0;
        $stub = new class($calls) implements AiGradingClientInterface {
            public function __construct(private int &$calls) {}
            public function proposeGrade(AttemptAnswer $answer): ?array
            {
                $this->calls++;

                return ['proposed_marks' => 9.0, 'confidence' => null, 'justification' => 'New.', 'model_version' => null];
            }
        };
        $this->app->instance(AiGradingClientInterface::class, $stub);

        app(CreateGradeProposal::class)->handle($answer->fresh());

        $this->assertSame(0, $calls);
        $this->assertDatabaseCount('grade_proposals', 1);
    }

    public function test_already_manually_graded_answer_discards_a_late_ai_response(): void
    {
        [$assessment, $question, $form, $formQuestion] = $this->assessmentWithQuestion('open_response', 10.0);
        $answer = $this->reviewRequiredAnswer($assessment, $form, $formQuestion, ['Answer text']);
        $answer->update([
            'grading_status' => GradingStatus::MANUALLY_GRADED,
            'grading_source' => GradingSource::MANUAL,
            'marks_awarded' => 7.0,
            'graded_at' => now(),
        ]);

        $stub = new class implements AiGradingClientInterface {
            public function proposeGrade(AttemptAnswer $answer): ?array
            {
                return ['proposed_marks' => 3.0, 'confidence' => null, 'justification' => 'Late AI response.', 'model_version' => null];
            }
        };
        $this->app->instance(AiGradingClientInterface::class, $stub);

        $this->assertNull(app(CreateGradeProposal::class)->handle($answer->fresh()));
        $this->assertDatabaseCount('grade_proposals', 0);
        $this->assertSame('7.00', (string) $answer->fresh()->marks_awarded);
    }

    public function test_already_accepted_answer_discards_a_late_duplicate_ai_response(): void
    {
        [$assessment, $question, $form, $formQuestion] = $this->assessmentWithQuestion('open_response', 10.0);
        $answer = $this->reviewRequiredAnswer($assessment, $form, $formQuestion, ['Answer text']);
        $answer->update([
            'grading_status' => GradingStatus::MANUALLY_GRADED,
            'grading_source' => GradingSource::AI_PROPOSED_HUMAN_ACCEPTED,
            'marks_awarded' => 8.0,
            'graded_at' => now(),
        ]);

        $stub = new class implements AiGradingClientInterface {
            public function proposeGrade(AttemptAnswer $answer): ?array
            {
                return ['proposed_marks' => 2.0, 'confidence' => null, 'justification' => 'Duplicate response.', 'model_version' => null];
            }
        };
        $this->app->instance(AiGradingClientInterface::class, $stub);

        $this->assertNull(app(CreateGradeProposal::class)->handle($answer->fresh()));
        $this->assertDatabaseCount('grade_proposals', 0);
        $this->assertSame('8.00', (string) $answer->fresh()->marks_awarded);
    }

    // --- Authorization -----------------------------------------------------

    public function test_grade_proposals_endpoint_is_scope_filtered_and_out_of_scope_instructor_sees_none(): void
    {
        [$assessment, $question, $form, $formQuestion] = $this->assessmentWithQuestion('open_response', 10.0);
        $answer = $this->reviewRequiredAnswer($assessment, $form, $formQuestion, ['Answer text']);
        $proposal = GradeProposal::query()->create([
            'attempt_answer_id' => $answer->id,
            'proposed_marks' => 5.0,
            'confidence' => null,
            'justification' => 'Test proposal.',
            'model_version' => null,
            'status' => GradeProposalStatus::PENDING,
        ]);

        Sanctum::actingAs($this->instructorWithNoScope(), ['*']);

        $this->getJson('/api/instructor/grade-proposals')
            ->assertOk()
            ->assertJsonPath('data', []);
    }

    public function test_out_of_scope_instructor_cannot_accept_a_proposal(): void
    {
        [$assessment, $question, $form, $formQuestion] = $this->assessmentWithQuestion('open_response', 10.0);
        $answer = $this->reviewRequiredAnswer($assessment, $form, $formQuestion, ['Answer text']);
        $proposal = GradeProposal::query()->create([
            'attempt_answer_id' => $answer->id,
            'proposed_marks' => 5.0,
            'confidence' => null,
            'justification' => 'Test proposal.',
            'model_version' => null,
            'status' => GradeProposalStatus::PENDING,
        ]);

        Sanctum::actingAs($this->instructorWithNoScope(), ['*']);

        $this->postJson("/api/instructor/grade-proposals/{$proposal->id}/accept", ['reason' => 'ok'])
            ->assertForbidden();

        $this->assertSame(GradeProposalStatus::PENDING, $proposal->fresh()->status);
    }

    public function test_privileged_admin_can_accept_any_proposal(): void
    {
        [$assessment, $question, $form, $formQuestion] = $this->assessmentWithQuestion('open_response', 10.0);
        $answer = $this->reviewRequiredAnswer($assessment, $form, $formQuestion, ['Answer text']);
        $proposal = GradeProposal::query()->create([
            'attempt_answer_id' => $answer->id,
            'proposed_marks' => 5.0,
            'confidence' => null,
            'justification' => 'Test proposal.',
            'model_version' => null,
            'status' => GradeProposalStatus::PENDING,
        ]);

        Sanctum::actingAs($this->instructorWithFullScope(), ['*']);

        $this->postJson("/api/instructor/grade-proposals/{$proposal->id}/accept", ['reason' => 'ok'])
            ->assertOk();

        $this->assertSame(GradeProposalStatus::ACCEPTED, $proposal->fresh()->status);
        $this->assertSame('5.00', (string) $answer->fresh()->marks_awarded);
    }
}
