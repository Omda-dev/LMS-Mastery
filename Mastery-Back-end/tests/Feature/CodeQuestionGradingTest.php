<?php

namespace Tests\Feature;

use App\Contracts\CodeExecution\CodeExecutionProviderInterface;
use App\Enums\RoleEnum;
use App\Models\Assessment;
use App\Models\AssessmentForm;
use App\Models\Question;
use App\Models\Student;
use App\Models\Topic;
use App\Models\User;
use App\Services\CodeExecution\Providers\Judge0CodeExecutionProvider;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Code V2, Phase 13 D/F: end-to-end grading through the real
 * attempt-start -> answer -> submit -> GradingService::gradeCode() pipeline,
 * exactly mirroring NumericToleranceGradingTest's structure so the two stay
 * comparable. Every "auto_graded" scenario here talks to a fake Judge0
 * (config('code_execution.provider' => 'judge0')), rebound explicitly per
 * test — the actual default (RefreshDatabase's) provider stays the null one,
 * proven separately in CodeExecutionServiceTest.
 */
class CodeQuestionGradingTest extends TestCase
{
    use \Illuminate\Foundation\Testing\RefreshDatabase;

    private function student(): User
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::STUDENT->value);
        Student::query()->create([
            'user_id' => $user->id,
            'external_id' => 'CODE-'.$user->id,
            'full_name' => 'Code Student',
            'status' => 'active',
        ]);

        return $user;
    }

    public static int $judge0CallCount = 0;

    private function useFakeJudge0(): void
    {
        config([
            'code_execution.enabled' => true,
            'code_execution.provider' => 'judge0',
            'code_execution.base_url' => 'http://judge0.test',
        ]);
        self::$judge0CallCount = 0;
        $this->app->bind(CodeExecutionProviderInterface::class, function () {
            $inner = new Judge0CodeExecutionProvider();

            return new class($inner) implements CodeExecutionProviderInterface {
                public function __construct(private $inner) {}
                public function runTestCase(array $request): array
                {
                    CodeQuestionGradingTest::$judge0CallCount++;
                    return $this->inner->runTestCase($request);
                }
                public function isAvailable(): bool { return $this->inner->isAvailable(); }
            };
        });
    }

    private function fakeJudge0Sequence(array $statusIds): void
    {
        Http::fake([
            'judge0.test/*' => Http::sequence(array_map(
                fn ($id) => Http::response(['status' => ['id' => $id], 'stdout' => '', 'stderr' => null, 'compile_output' => null, 'time' => '0.01', 'memory' => 1000]),
                $statusIds,
            )),
        ]);
    }

    /** @return array{0: Assessment, 1: \App\Models\Question, 2: \Illuminate\Database\Eloquent\Model} */
    private function assessmentWithCodeQuestion(array $correctAnswer, int $marks = 10): array
    {
        $creator = User::factory()->create();
        $assessment = Assessment::query()->create([
            'created_by' => $creator->id,
            'title' => 'Code Exam',
            'type' => 'course_exam',
            'status' => 'published',
            'is_graded' => true,
            'attempt_limit' => 5,
            'duration_minutes' => 30,
        ]);
        $topic = Topic::query()->create(['name' => 'Code Topic '.uniqid(), 'is_active' => true]);
        $question = Question::query()->create([
            'created_by' => $creator->id,
            'topic_id' => $topic->id,
            'source' => 'human_authored',
            'status' => 'approved',
            'difficulty' => 'medium',
            'mark' => $marks,
            'language' => 'en',
            'type' => 'code',
            'content' => 'Write a function that sums two numbers.',
            'options' => null,
            'correct_answer' => $correctAnswer,
        ]);
        $form = AssessmentForm::query()->create([
            'assessment_id' => $assessment->id,
            'form_index' => 1,
            'version' => '1',
            'deterministic_seed' => 'code-'.uniqid(),
        ]);
        $formQuestion = $form->formQuestions()->create([
            'question_id' => $question->id,
            'position' => 1,
            'question_snapshot' => [
                // Matches DeterministicAssemblyService exactly: no
                // coding_config/test_cases/language field exists here —
                // confirmed by reading that service directly.
                'version_at' => $question->updated_at?->toISOString(),
                'content' => $question->content,
                'type' => 'code',
                'options' => [],
                'answer_key' => Question::normalizeAnswerKey($question->correct_answer),
                'marks' => $marks,
            ],
            'points' => $marks,
        ]);

        return [$assessment, $question, $formQuestion];
    }

    private function attemptAndSubmit(Assessment $assessment, $formQuestion, string $sourceCode): array
    {
        $user = $this->student();
        Sanctum::actingAs($user, ['*']);

        $attemptId = $this->postJson("/api/student/assessments/{$assessment->id}/attempts")
            ->assertCreated()->json('data.id');

        $this->postJson("/api/student/attempts/{$attemptId}/answers", [
            'assessment_form_question_id' => $formQuestion->id,
            'answer' => [$sourceCode],
        ])->assertOk();

        $this->postJson("/api/student/attempts/{$attemptId}/submit")
            ->assertOk()->assertJsonPath('data.state', 'submitted');

        $answer = \App\Models\AttemptAnswer::query()
            ->where('attempt_id', $attemptId)
            ->where('assessment_form_question_id', $formQuestion->id)
            ->first();

        return [
            'marks_awarded' => (float) $answer->marks_awarded,
            'grading_status' => $answer->grading_status?->value,
            'execution_result' => $answer->execution_result,
        ];
    }

    private function twoTestCoreCorrectAnswer(): array
    {
        return [
            'starter_code' => 'def add(a, b):\n    pass\n',
            'rubric' => 'Must return a + b.',
            'coding_config' => [
                'language' => 'python',
                'visible_tests' => [['input' => '1 2', 'expected_output' => '3']],
                'hidden_tests' => [['input' => '5 5', 'expected_output' => '10']],
            ],
        ];
    }

    // ---- A: fully passing / failing / partial ----

    public function test_all_tests_passing_awards_full_marks(): void
    {
        $this->useFakeJudge0();
        $this->fakeJudge0Sequence([3, 3]);
        [$assessment, , $fq] = $this->assessmentWithCodeQuestion($this->twoTestCoreCorrectAnswer(), 10);

        $result = $this->attemptAndSubmit($assessment, $fq, 'def add(a, b): return a + b');

        $this->assertSame('auto_graded', $result['grading_status']);
        $this->assertSame(10.0, $result['marks_awarded']);
        $this->assertSame(2, $result['execution_result']['tests_total']);
        $this->assertSame(2, $result['execution_result']['tests_passed']);
    }

    public function test_partial_pass_awards_proportional_marks(): void
    {
        $this->useFakeJudge0();
        $this->fakeJudge0Sequence([3, 4]); // 1 pass, 1 wrong answer
        [$assessment, , $fq] = $this->assessmentWithCodeQuestion($this->twoTestCoreCorrectAnswer(), 10);

        $result = $this->attemptAndSubmit($assessment, $fq, 'def add(a, b): return a + b if a == 1 else 0');

        $this->assertSame('auto_graded', $result['grading_status']);
        $this->assertSame(5.0, $result['marks_awarded']);
    }

    public function test_zero_tests_passing_awards_zero_but_still_auto_graded(): void
    {
        $this->useFakeJudge0();
        $this->fakeJudge0Sequence([4, 4]);
        [$assessment, , $fq] = $this->assessmentWithCodeQuestion($this->twoTestCoreCorrectAnswer(), 10);

        $result = $this->attemptAndSubmit($assessment, $fq, 'def add(a, b): return 0');

        $this->assertSame('auto_graded', $result['grading_status'], 'Wrong output is a confident result, not an infra failure.');
        $this->assertSame(0.0, $result['marks_awarded']);
    }

    // ---- C/D: compile / runtime / timeout distinct from infra failure ----

    public function test_a_compile_error_is_graded_as_a_failed_submission_not_sent_to_review(): void
    {
        $this->useFakeJudge0();
        $this->fakeJudge0Sequence([6, 6]);
        [$assessment, , $fq] = $this->assessmentWithCodeQuestion($this->twoTestCoreCorrectAnswer(), 10);

        $result = $this->attemptAndSubmit($assessment, $fq, 'def add(a, b return a + b');

        $this->assertSame('auto_graded', $result['grading_status']);
        $this->assertSame(0.0, $result['marks_awarded']);
        $this->assertSame('compile_error', $result['execution_result']['test_results'][0]['status']);
    }

    public function test_an_execution_service_failure_is_review_required_never_zero_awarded_as_final(): void
    {
        $this->useFakeJudge0();
        Http::fake(['judge0.test/*' => Http::response(['error' => 'boom'], 500)]);
        [$assessment, , $fq] = $this->assessmentWithCodeQuestion($this->twoTestCoreCorrectAnswer(), 10);

        $result = $this->attemptAndSubmit($assessment, $fq, 'def add(a, b): return a + b');

        $this->assertSame('review_required', $result['grading_status']);
        $this->assertSame('bad_response', $result['execution_result']['reason']);
    }

    public function test_a_question_with_no_configured_test_cases_is_review_required(): void
    {
        [$assessment, , $fq] = $this->assessmentWithCodeQuestion([
            'starter_code' => 'def add(a, b): pass',
            'rubric' => 'Must return a + b.',
        ], 10);

        $result = $this->attemptAndSubmit($assessment, $fq, 'def add(a, b): return a + b');

        $this->assertSame('review_required', $result['grading_status']);
        $this->assertSame('not_configured_for_execution', $result['execution_result']['reason']);
    }

    // ---- F (mandatory): version safety ----

    /**
     * The mandatory Phase 13-F test: assemble a code question with config A
     * (tests that only a correct `a + b` solution passes), then edit the
     * LIVE question to config B (tests that only `return 0` passes) —
     * simulating an instructor editing the question after the form was
     * already delivered. The student's submission (a genuine `a + b`
     * solution matching the ORIGINAL config) must NOT be graded against the
     * new live config B. Since coding_config is never frozen into
     * question_snapshot (confirmed by reading DeterministicAssemblyService),
     * there is no way to recover config A at grade time — so the only safe
     * outcome is REVIEW_REQUIRED, never silently grading against B.
     */
    public function test_grading_never_uses_a_code_config_edited_after_the_form_was_assembled(): void
    {
        $this->useFakeJudge0();
        \Illuminate\Support\Carbon::setTestNow('2026-09-01 10:00:00');
        [$assessment, $question, $fq] = $this->assessmentWithCodeQuestion($this->twoTestCoreCorrectAnswer(), 10);

        // Instructor edits the live question a day later: config B now only
        // accepts a solution that always returns 0. A real wall-clock delta
        // (not just a same-second update) is required for updated_at to
        // actually differ from the snapshot's frozen version_at.
        \Illuminate\Support\Carbon::setTestNow('2026-09-02 10:00:00');
        $question->update(['correct_answer' => [
            'starter_code' => 'def add(a, b):\n    pass\n',
            'rubric' => 'Must return 0 always (edited).',
            'coding_config' => [
                'language' => 'python',
                'visible_tests' => [['input' => '1 2', 'expected_output' => '0']],
            ],
        ]]);
        $this->assertNotSame($question->fresh()->updated_at->toISOString(), $fq->question_snapshot['version_at']);

        // If graded against B, Judge0 would never even be called with these
        // stubbed responses in a way that matters — the assertion below is
        // what actually proves the fix: no test execution happens at all.
        Http::fake(['judge0.test/*' => Http::response(['status' => ['id' => 3], 'stdout' => '', 'stderr' => null, 'compile_output' => null, 'time' => '0.01', 'memory' => 1000])]);

        $result = $this->attemptAndSubmit($assessment, $fq->fresh(), 'def add(a, b): return a + b');
        \Illuminate\Support\Carbon::setTestNow();

        $this->assertSame('review_required', $result['grading_status'], 'A code question edited after assembly must never be auto-graded against the drifted config.');
        $this->assertSame('version_drift', $result['execution_result']['reason']);
        Http::assertNothingSent();
    }

    public function test_grading_still_executes_when_the_question_is_unchanged_since_assembly(): void
    {
        $this->useFakeJudge0();
        $this->fakeJudge0Sequence([3, 3]);
        [$assessment, , $fq] = $this->assessmentWithCodeQuestion($this->twoTestCoreCorrectAnswer(), 10);

        $result = $this->attemptAndSubmit($assessment, $fq, 'def add(a, b): return a + b');

        $this->assertSame('auto_graded', $result['grading_status']);
        $this->assertSame(10.0, $result['marks_awarded']);
    }

    /**
     * Code V2 audit finding (found BY this feature, not pre-existing test
     * coverage): Laravel's automatic event discovery was independently
     * registering GradeSubmittedAttempt in addition to AppServiceProvider's
     * own explicit Event::listen(), so every attempt submission graded
     * TWICE — silently harmless for every pure-function auto-grader
     * (single/multiple choice, true/false, numeric, short answer all just
     * overwrote marks_awarded with the same value), but for code execution
     * it would silently double every submission's calls to the external
     * sandbox. Fixed via `->withEvents(discover: false)` in bootstrap/app.php.
     * This test is the regression guard: exactly `tests_total` provider
     * calls per submission, never double.
     */
    public function test_a_submission_calls_the_execution_provider_exactly_once_per_test_case_never_twice(): void
    {
        $this->useFakeJudge0();
        $this->fakeJudge0Sequence([3, 3]);
        [$assessment, , $fq] = $this->assessmentWithCodeQuestion($this->twoTestCoreCorrectAnswer(), 10);

        $this->attemptAndSubmit($assessment, $fq, 'def add(a, b): return a + b');

        $this->assertSame(2, self::$judge0CallCount, 'Grading must not run more than once per submission.');
    }

    // ---- E: hidden test data never reaches the student, even after release ----

    public function test_hidden_test_expected_output_never_appears_in_the_students_own_view_of_their_result(): void
    {
        $this->useFakeJudge0();
        $this->fakeJudge0Sequence([3, 3]);
        [$assessment, , $fq] = $this->assessmentWithCodeQuestion($this->twoTestCoreCorrectAnswer(), 10);

        $user = $this->student();
        Sanctum::actingAs($user, ['*']);
        $attemptId = $this->postJson("/api/student/assessments/{$assessment->id}/attempts")->assertCreated()->json('data.id');
        $this->postJson("/api/student/attempts/{$attemptId}/answers", [
            'assessment_form_question_id' => $fq->id,
            'answer' => ['def add(a, b): return a + b'],
        ])->assertOk();
        $this->postJson("/api/student/attempts/{$attemptId}/submit")->assertOk();

        \App\Models\Attempt::query()->whereKey($attemptId)->update(['released_at' => now()]);

        $body = $this->getJson("/api/student/attempts/{$attemptId}")->assertOk()->json();
        $raw = json_encode($body);

        // The hidden test's expected_output ("10") must never leak, even
        // though it was used server-side for grading and IS stored in the
        // instructor-facing execution_result column. Matched narrowly (the
        // literal JSON key/value pair) rather than a bare "10" substring,
        // since random UUIDs elsewhere in the payload could coincidentally
        // contain that digit sequence.
        $this->assertStringNotContainsString('expected_output":"10"', $raw);
        $answerPayload = collect($body['data']['answers'])->firstWhere('assessment_form_question_id', $fq->id);
        $this->assertCount(1, $answerPayload['execution_result']['test_results'], 'Only the one visible test may reach the student.');
        $this->assertSame('3', $answerPayload['execution_result']['test_results'][0]['expected_output']);
    }
}
