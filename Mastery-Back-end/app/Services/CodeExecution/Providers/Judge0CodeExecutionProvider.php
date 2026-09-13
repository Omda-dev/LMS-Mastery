<?php

namespace App\Services\CodeExecution\Providers;

use App\Contracts\CodeExecution\CodeExecutionProviderInterface;
use App\Exceptions\CodeExecutionException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * HTTP client for a Judge0-CE-compatible REST API (https://judge0.com) —
 * NOT installed, started, or managed by this codebase. Judge0 is an
 * open-source, self-hosted execution service that itself provides the actual
 * process/container isolation (cgroups + isolate); this class only ever
 * sends it a `{language_id, source_code, stdin, expected_output}` submission
 * over HTTP and reads back its verdict. If no such service is reachable at
 * config('code_execution.base_url'), every call fails closed via
 * CodeExecutionException — this class never falls back to running anything
 * locally.
 *
 * `wait=true` (synchronous submission) is used deliberately, matching this
 * codebase's existing "no background job for grading" architecture
 * (GradeAttempt runs inside one DB transaction) — acceptable because a
 * single test case's provider-side timeout is bounded by
 * config('code_execution.max_timeout_ms').
 */
class Judge0CodeExecutionProvider implements CodeExecutionProviderInterface
{
    public function isAvailable(): bool
    {
        return (bool) config('code_execution.enabled') && filled(config('code_execution.base_url'));
    }

    /**
     * @param  array{language: string, source_code: string, stdin: string, expected_output: string, timeout_ms: int, memory_limit_mb: int}  $request
     * @return array{status: string, passed: bool, stdout: string, stderr: string, compile_output: ?string, execution_time_ms: ?float, memory_used_kb: ?int}
     */
    public function runTestCase(array $request): array
    {
        if (! $this->isAvailable()) {
            throw CodeExecutionException::disabled();
        }

        $languageId = config("code_execution.languages.{$request['language']}.judge0_language_id");
        if ($languageId === null) {
            throw CodeExecutionException::unsupportedLanguage($request['language']);
        }

        $headers = ['Accept' => 'application/json'];
        if (filled(config('code_execution.api_key'))) {
            $headers['X-Auth-Token'] = (string) config('code_execution.api_key');
        }

        try {
            $response = Http::baseUrl((string) config('code_execution.base_url'))
                ->timeout((int) config('code_execution.timeout', 15))
                ->connectTimeout(5)
                ->withHeaders($headers)
                ->acceptJson()
                ->asJson()
                ->post('/submissions', [
                    'base64_encoded' => false,
                    'wait' => true,
                    'language_id' => $languageId,
                    'source_code' => $request['source_code'],
                    'stdin' => $request['stdin'],
                    'expected_output' => $request['expected_output'],
                    'cpu_time_limit' => max(1, (int) round($request['timeout_ms'] / 1000)),
                    'memory_limit' => $request['memory_limit_mb'] * 1024,
                    // Judge0's own sandbox controls — never relaxed by this client.
                    'enable_network' => false,
                ]);
        } catch (ConnectionException $e) {
            Log::warning('[CodeExecution] connection failure calling Judge0', ['error' => $e->getMessage()]);

            throw str_contains(strtolower($e->getMessage()), 'timed out')
                ? CodeExecutionException::timeout($e)
                : CodeExecutionException::unreachable($e);
        }

        if ($response->failed()) {
            Log::warning('[CodeExecution] non-2xx from Judge0', ['status' => $response->status()]);

            throw CodeExecutionException::badResponse($response->status());
        }

        $body = $response->json();
        if (! is_array($body) || ! isset($body['status']['id'])) {
            Log::warning('[CodeExecution] unreadable Judge0 response', ['body' => $response->body()]);

            throw CodeExecutionException::invalidPayload();
        }

        return $this->normalize($body);
    }

    /**
     * Judge0 status ids: 3 = Accepted, 4 = Wrong Answer, 5 = Time Limit
     * Exceeded, 6 = Compilation Error, 7-12 = various Runtime Errors,
     * 13 = Internal Error, 14 = Exec Format Error. See
     * https://ce.judge0.com/#statuses-and-languages-status-get.
     */
    private function normalize(array $body): array
    {
        $statusId = (int) $body['status']['id'];
        $maxBytes = (int) config('code_execution.max_output_bytes', 8192);

        $status = match (true) {
            $statusId === 3 => 'passed',
            $statusId === 4 => 'failed',
            $statusId === 5 => 'timeout',
            $statusId === 6 => 'compile_error',
            $statusId >= 7 && $statusId <= 12 => 'runtime_error',
            default => 'infra_error',
        };

        if ($status === 'infra_error') {
            throw CodeExecutionException::badResponse(200);
        }

        return [
            'status' => $status,
            'passed' => $status === 'passed',
            'stdout' => $this->truncate((string) ($body['stdout'] ?? ''), $maxBytes),
            'stderr' => $this->truncate((string) ($body['stderr'] ?? ''), $maxBytes),
            'compile_output' => $body['compile_output'] !== null
                ? $this->truncate((string) $body['compile_output'], $maxBytes)
                : null,
            'execution_time_ms' => is_numeric($body['time'] ?? null) ? ((float) $body['time']) * 1000 : null,
            'memory_used_kb' => is_numeric($body['memory'] ?? null) ? (int) $body['memory'] : null,
        ];
    }

    private function truncate(string $value, int $maxBytes): string
    {
        return strlen($value) > $maxBytes ? substr($value, 0, $maxBytes)."\n…(truncated)" : $value;
    }
}
