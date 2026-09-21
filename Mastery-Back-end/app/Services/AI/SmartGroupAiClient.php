<?php

namespace App\Services\AI;

use Exception;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class SmartGroupAiClient
{
    /**
     * Dispatch Smart Group practice exam and proposal generation to FastAPI AI service.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>|null
     */
    public function generatePracticeExam(array $payload): ?array
    {
        if (! config('smart_group.enabled', true)) {
            Log::info('SmartGroupAiClient: Smart Group AI generation disabled via config');
            return null;
        }

        $baseUrl = rtrim((string) config('smart_group.base_url', 'http://127.0.0.1:8003'), '/');
        $endpoint = $baseUrl . '/api/v1/smart-groups/practice-exam';
        $timeout = (int) config('smart_group.timeout', 45);
        $correlationId = (string) Str::uuid();

        Log::info('SmartGroupAiClient: Dispatching Smart Group generation request to AI service', [
            'correlation_id' => $correlationId,
            'endpoint' => $endpoint,
            'module_ids' => $payload['module_ids'] ?? [],
            'session_ids' => $payload['session_ids'] ?? [],
        ]);

        $startTime = microtime(true);

        try {
            $response = Http::timeout($timeout)
                ->acceptJson()
                ->asJson()
                ->withHeaders([
                    'X-Mastery-Service' => 'SmartGroups',
                    'X-Correlation-ID' => $correlationId,
                ])
                ->post($endpoint, $payload);

            $durationMs = round((microtime(true) - $startTime) * 1000, 2);

            if (! $response->successful()) {
                Log::warning('SmartGroupAiClient: Upstream AI service returned non-success status', [
                    'correlation_id' => $correlationId,
                    'status' => $response->status(),
                    'duration_ms' => $durationMs,
                    'body' => Str::limit($response->body(), 500),
                ]);
                return null;
            }

            $body = $response->json();

            if (! is_array($body) || (! isset($body['questions']) && ! isset($body['generated_exam']))) {
                Log::warning('SmartGroupAiClient: Upstream response missing required questions array structure', [
                    'correlation_id' => $correlationId,
                    'duration_ms' => $durationMs,
                ]);
                return null;
            }

            Log::info('SmartGroupAiClient: Smart Group practice exam successfully received from AI service', [
                'correlation_id' => $correlationId,
                'questions_count' => count($body['questions'] ?? []),
                'duration_ms' => $durationMs,
            ]);

            return $body;
        } catch (ConnectionException $e) {
            $durationMs = round((microtime(true) - $startTime) * 1000, 2);
            Log::warning('SmartGroupAiClient: Connection timeout or unreachable host', [
                'correlation_id' => $correlationId,
                'duration_ms' => $durationMs,
                'endpoint' => $endpoint,
                'error' => $e->getMessage(),
            ]);
            return null;
        } catch (Exception $e) {
            $durationMs = round((microtime(true) - $startTime) * 1000, 2);
            Log::warning('SmartGroupAiClient: Generation call failed unexpectedly', [
                'correlation_id' => $correlationId,
                'duration_ms' => $durationMs,
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }
}
