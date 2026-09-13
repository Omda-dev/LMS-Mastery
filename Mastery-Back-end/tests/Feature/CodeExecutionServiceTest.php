<?php

namespace Tests\Feature;

use App\Contracts\CodeExecution\CodeExecutionProviderInterface;
use App\Services\CodeExecution\CodeExecutionService;
use App\Services\CodeExecution\CodeQuestionConfig;
use App\Services\CodeExecution\Providers\Judge0CodeExecutionProvider;
use App\Services\CodeExecution\Providers\NullCodeExecutionProvider;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Code V2, Phase 13 A/C/D/E: unit-level coverage of CodeQuestionConfig's
 * normalization rules and CodeExecutionService's orchestration, independent
 * of the full attempt/grading HTTP flow (covered separately in
 * CodeQuestionGradingTest).
 */
class CodeExecutionServiceTest extends TestCase
{
    private function judge0Response(int $statusId, array $overrides = []): array
    {
        $labels = [3 => 'Accepted', 4 => 'Wrong Answer', 5 => 'Time Limit Exceeded', 6 => 'Compilation Error', 11 => 'Runtime Error'];

        return array_merge([
            'status' => ['id' => $statusId, 'description' => $labels[$statusId] ?? 'Unknown'],
            'stdout' => "ok\n",
            'stderr' => null,
            'compile_output' => null,
            'time' => '0.012',
            'memory' => 3392,
        ], $overrides);
    }

    private function judge0Service(): CodeExecutionService
    {
        config([
            'code_execution.enabled' => true,
            'code_execution.provider' => 'judge0',
            'code_execution.base_url' => 'http://judge0.test',
        ]);

        return new CodeExecutionService(new Judge0CodeExecutionProvider());
    }

    // ---- CodeQuestionConfig normalization ----

    public function test_ai_test_cases_default_to_hidden_when_unmarked(): void
    {
        $config = CodeQuestionConfig::fromCorrectAnswer([
            'starter_code' => '',
            'rubric' => 'Must return the correct count.',
            'coding_config' => [
                'language' => 'python',
                'test_cases' => [
                    ['input' => 'a', 'expected_output' => '1'],
                ],
            ],
        ]);

        $this->assertCount(0, $config->visibleTests);
        $this->assertCount(1, $config->hiddenTests);
        $this->assertSame([], $config->studentSafe()['visible_tests']);
    }

    public function test_a_test_case_explicitly_marked_visible_is_shown_to_students(): void
    {
        $config = CodeQuestionConfig::fromCorrectAnswer([
            'coding_config' => [
                'language' => 'python',
                'test_cases' => [
                    ['input' => 'a', 'expected_output' => '1', 'visible' => true],
                    ['input' => 'b', 'expected_output' => '2'],
                ],
            ],
        ]);

        $this->assertCount(1, $config->visibleTests);
        $this->assertCount(1, $config->hiddenTests);
    }

    public function test_reference_solution_and_rubric_are_never_part_of_student_safe(): void
    {
        $config = CodeQuestionConfig::fromCorrectAnswer([
            'starter_code' => 'def f(): pass',
            'rubric' => 'Secret grading rubric',
            'reference_solution' => 'def f(): return 42',
            'coding_config' => ['language' => 'python', 'visible_tests' => [['input' => '', 'expected_output' => '42']]],
        ]);

        $safe = $config->studentSafe();
        $this->assertArrayNotHasKey('rubric', $safe);
        $this->assertArrayNotHasKey('reference_solution', $safe);
        $this->assertArrayNotHasKey('hidden_tests', $safe);
        $this->assertSame('def f(): pass', $safe['starter_code']);
    }

    public function test_a_question_with_no_test_cases_at_all_is_not_executable(): void
    {
        $config = CodeQuestionConfig::fromCorrectAnswer(['starter_code' => '', 'rubric' => 'Manual review only']);
        $this->assertFalse($config->isExecutable());
    }

    public function test_a_disallowed_language_is_not_executable(): void
    {
        $config = CodeQuestionConfig::fromCorrectAnswer([
            'coding_config' => ['language' => 'ruby', 'test_cases' => [['input' => '', 'expected_output' => '1']]],
        ]);
        $this->assertFalse($config->isExecutable());
    }

    // ---- CodeExecutionService orchestration ----

    public function test_null_provider_is_bound_by_default_and_never_executes(): void
    {
        $this->assertInstanceOf(NullCodeExecutionProvider::class, app(CodeExecutionProviderInterface::class));
    }

    public function test_default_environment_routes_an_otherwise_valid_submission_to_review_required(): void
    {
        // No Http::fake, no config override — this IS the actual default
        // posture of this development environment (no Judge0 deployed).
        $config = CodeQuestionConfig::fromCorrectAnswer([
            'coding_config' => ['language' => 'python', 'visible_tests' => [['input' => '', 'expected_output' => '1']]],
        ]);

        $result = app(CodeExecutionService::class)->run($config, 'print(1)');

        $this->assertSame('review_required', $result['outcome']);
        $this->assertSame('execution_service_unavailable', $result['reason']);
        $this->assertSame(0, $result['tests_passed']);
    }

    public function test_all_passing_tests_are_reported_as_auto_graded(): void
    {
        Http::fake(['judge0.test/*' => Http::response($this->judge0Response(3))]);

        $config = CodeQuestionConfig::fromCorrectAnswer([
            'coding_config' => ['language' => 'python', 'visible_tests' => [
                ['input' => '', 'expected_output' => 'ok'],
                ['input' => '', 'expected_output' => 'ok'],
            ]],
        ]);

        $result = $this->judge0Service()->run($config, 'print("ok")');

        $this->assertSame('auto_graded', $result['outcome']);
        $this->assertSame(2, $result['tests_total']);
        $this->assertSame(2, $result['tests_passed']);
    }

    public function test_a_compile_error_counts_as_a_failed_test_not_an_infra_failure(): void
    {
        Http::fake(['judge0.test/*' => Http::response($this->judge0Response(6, ['compile_output' => 'SyntaxError']))]);

        $config = CodeQuestionConfig::fromCorrectAnswer([
            'coding_config' => ['language' => 'python', 'visible_tests' => [['input' => '', 'expected_output' => 'ok']]],
        ]);

        $result = $this->judge0Service()->run($config, 'def f(:');

        $this->assertSame('auto_graded', $result['outcome']);
        $this->assertSame(0, $result['tests_passed']);
        $this->assertSame('compile_error', $result['test_results'][0]['status']);
    }

    public function test_a_provider_connection_failure_fails_the_whole_submission_to_review_not_partial(): void
    {
        Http::fake(['judge0.test/*' => Http::response(['error' => 'boom'], 500)]);

        $config = CodeQuestionConfig::fromCorrectAnswer([
            'coding_config' => ['language' => 'python', 'visible_tests' => [
                ['input' => '', 'expected_output' => 'ok'],
                ['input' => '', 'expected_output' => 'ok'],
            ]],
        ]);

        $result = $this->judge0Service()->run($config, 'print("ok")');

        $this->assertSame('review_required', $result['outcome']);
        $this->assertSame('bad_response', $result['reason']);
        $this->assertSame([], $result['test_results']);
    }

    public function test_an_unsupported_language_never_reaches_the_provider(): void
    {
        Http::fake(); // any call at all fails the test via assertNothingSent below

        $config = CodeQuestionConfig::fromCorrectAnswer([
            'coding_config' => ['language' => 'ruby', 'test_cases' => [['input' => '', 'expected_output' => '1']]],
        ]);

        $result = $this->judge0Service()->run($config, 'puts 1');

        $this->assertSame('review_required', $result['outcome']);
        $this->assertSame('not_configured_for_execution', $result['reason']);
        Http::assertNothingSent();
    }
}
