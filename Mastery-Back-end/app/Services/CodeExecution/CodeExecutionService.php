<?php

namespace App\Services\CodeExecution;

use App\Contracts\CodeExecution\CodeExecutionProviderInterface;
use App\Exceptions\CodeExecutionException;
use Illuminate\Support\Facades\Log;

/**
 * The one place GradingService calls to grade a CODE submission. Owns
 * nothing about HOW code runs (that is the bound CodeExecutionProviderInterface's
 * job — see NullCodeExecutionProvider / Judge0CodeExecutionProvider); this
 * class only decides WHETHER it's safe to try, runs every configured test
 * case, and normalizes the result into one of two outcomes GradingService
 * understands: 'auto_graded' (a confident, student-caused result — pass,
 * fail, compile/runtime error, timeout) or 'review_required' (an
 * infrastructure/configuration problem that must never be scored as a zero).
 *
 * Never executes anything itself — every test case goes through the bound
 * CodeExecutionProviderInterface, which talks to an external, already
 * isolated sandbox over HTTP. No exec()/shell_exec()/proc_open() anywhere in
 * this class.
 */
class CodeExecutionService
{
    /** Defensive upper bound on how many test cases one submission ever runs. */
    private const MAX_TESTS = 50;

    public function __construct(private readonly CodeExecutionProviderInterface $provider)
    {
    }

    /**
     * @return array{
     *     outcome: 'auto_graded'|'review_required',
     *     reason: ?string,
     *     provider: string,
     *     tests_total: int,
     *     tests_passed: int,
     *     test_results: list<array<string, mixed>>,
     * }
     */
    public function run(CodeQuestionConfig $config, string $sourceCode): array
    {
        $provider = (string) config('code_execution.provider', 'null');

        if (! $config->isExecutable()) {
            return $this->reviewRequired('not_configured_for_execution', $provider);
        }

        if (! array_key_exists($config->language, (array) config('code_execution.languages', []))) {
            Log::info('[CodeExecution] question language is outside the allowlist; routed to manual review', [
                'language' => $config->language,
            ]);

            return $this->reviewRequired('unsupported_language', $provider);
        }

        if (! $this->provider->isAvailable()) {
            Log::info('[CodeExecution] execution provider unavailable; routed to manual review', ['provider' => $provider]);

            return $this->reviewRequired('execution_service_unavailable', $provider);
        }

        $tests = $config->allTests();
        if (count($tests) > self::MAX_TESTS) {
            Log::warning('[CodeExecution] question has more test cases than the safety cap', [
                'count' => count($tests),
            ]);

            return $this->reviewRequired('malformed_config', $provider);
        }

        $timeoutMs = min(
            (int) config('code_execution.default_timeout_ms', 5000),
            (int) config('code_execution.max_timeout_ms', 10000)
        );
        $memoryMb = min(
            (int) config('code_execution.default_memory_limit_mb', 256),
            (int) config('code_execution.max_memory_limit_mb', 512)
        );

        $results = [];
        $visibleCount = count($config->visibleTests);

        // Phase 12 observability: language + test count only — never the
        // student's source code, never stdin/expected_output (could itself
        // be sensitive/answer-revealing for a hidden test), never any
        // provider credential.
        Log::info('[CodeExecution] execution requested', [
            'language' => $config->language,
            'tests_total' => count($tests),
            'provider' => $provider,
        ]);

        foreach ($tests as $index => $test) {
            try {
                $outcome = $this->provider->runTestCase([
                    'language' => $config->language,
                    'source_code' => $sourceCode,
                    'stdin' => $test['input'],
                    'expected_output' => $test['expected_output'],
                    'timeout_ms' => $timeoutMs,
                    'memory_limit_mb' => $memoryMb,
                ]);
            } catch (CodeExecutionException $e) {
                Log::info('[CodeExecution] execution failed for a submission; falling back to manual review', [
                    'reason' => $e->reason,
                ]);

                // Fail-closed on the FIRST infra problem: a partially-run
                // batch would be ambiguous (some tests may have "passed"
                // only because the provider was already degrading), so the
                // whole submission goes to review rather than a mixed
                // auto+manual result.
                return $this->reviewRequired($e->reason, $provider);
            }

            $results[] = [
                'visible' => $index < $visibleCount,
                'status' => $outcome['status'],
                'passed' => $outcome['passed'],
                'stdout' => $outcome['stdout'],
                'stderr' => $outcome['stderr'],
                'compile_output' => $outcome['compile_output'],
                'expected_output' => $test['expected_output'],
                'execution_time_ms' => $outcome['execution_time_ms'],
                'memory_used_kb' => $outcome['memory_used_kb'],
            ];
        }

        return [
            'outcome' => 'auto_graded',
            'reason' => null,
            'provider' => $provider,
            'tests_total' => count($results),
            'tests_passed' => count(array_filter($results, fn (array $r) => $r['passed'])),
            'test_results' => $results,
        ];
    }

    private function reviewRequired(string $reason, string $provider): array
    {
        return [
            'outcome' => 'review_required',
            'reason' => $reason,
            'provider' => $provider,
            'tests_total' => 0,
            'tests_passed' => 0,
            'test_results' => [],
        ];
    }
}
