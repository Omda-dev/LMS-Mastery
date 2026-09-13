<?php

namespace App\Contracts\CodeExecution;

use App\Exceptions\CodeExecutionException;

/**
 * The one boundary between Laravel and a code-execution sandbox. Every
 * implementation MUST run untrusted student code outside this PHP process —
 * this interface exists specifically so CodeExecutionService and
 * GradingService never talk to a sandbox/provider directly, and so no
 * implementation can quietly become `exec()`/`shell_exec()`/`Process::run()`
 * against the host.
 */
interface CodeExecutionProviderInterface
{
    /**
     * Run one submission against one test case and report what happened.
     * Never throws for a student-caused outcome (wrong output, compile
     * error, runtime error, timeout) — those are ordinary, expected results.
     * Only throws CodeExecutionException for a genuine infrastructure
     * problem (unreachable, disabled, malformed provider response) that the
     * caller must NOT treat as "the student's code is wrong".
     *
     * @param  array{
     *     language: string,
     *     source_code: string,
     *     stdin: string,
     *     expected_output: string,
     *     timeout_ms: int,
     *     memory_limit_mb: int,
     * }  $request
     * @return array{
     *     status: string,
     *     passed: bool,
     *     stdout: string,
     *     stderr: string,
     *     compile_output: ?string,
     *     execution_time_ms: ?float,
     *     memory_used_kb: ?int,
     * }
     *
     * @throws CodeExecutionException
     */
    public function runTestCase(array $request): array;

    /**
     * Cheap, side-effect-free check used by CodeExecutionService before it
     * commits to running any test case at all (e.g. config('...enabled') and,
     * for a real provider, that credentials/base_url are actually set).
     */
    public function isAvailable(): bool;
}
