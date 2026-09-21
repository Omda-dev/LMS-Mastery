<?php

namespace App\Services\Planning;

use Exception;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class DailyPlanAiClient
{
    /**
     * Send normalized context to AI and receive generated daily plan JSON.
     * Returns null on any failure to safely trigger deterministic fallback.
     *
     * @param array<string, mixed> $context
     * @return array<string, mixed>|null
     */
    public function generate(array $context): ?array
    {
        if (! config('daily_plan.enabled', false)) {
            Log::info('DailyPlanAiClient: AI generation disabled via config, bypassing to deterministic fallback');
            return null;
        }

        $baseUrl = rtrim((string) config('daily_plan.base_url', 'http://127.0.0.1:8003'), '/');
        $endpoint = $baseUrl . '/api/daily-plan/generate';
        $timeout = (int) config('daily_plan.timeout', 30);
        $correlationId = (string) Str::uuid();
        $studentId = $context['student']['student_id'] ?? $context['student_id'] ?? 'unknown';

        Log::info('DailyPlanAiClient: Dispatching daily plan generation request to AI service', [
            'correlation_id' => $correlationId,
            'student_id' => $studentId,
            'endpoint' => $endpoint,
        ]);

        $startTime = microtime(true);

        try {
            $response = Http::timeout($timeout)
                ->retry(2, 200, throw: false)
                ->acceptJson()
                ->withHeaders([
                    'X-Mastery-Service' => 'DailyPlanner',
                    'X-Correlation-ID' => $correlationId,
                ])
                ->post($endpoint, $context);

            $durationMs = round((microtime(true) - $startTime) * 1000, 2);

            if (! $response->successful()) {
                Log::warning('DailyPlanAiClient: Upstream AI service returned non-success status', [
                    'correlation_id' => $correlationId,
                    'status' => $response->status(),
                    'duration_ms' => $durationMs,
                    'body' => Str::limit($response->body(), 500),
                ]);
                return null;
            }

            $body = $response->json();
            $items = is_array($body) ? ($body['items'] ?? $body['plan_items'] ?? null) : null;
            if (! is_array($body) || ! is_array($items)) {
                Log::warning('DailyPlanAiClient: Upstream response missing required items array structure', [
                    'correlation_id' => $correlationId,
                    'duration_ms' => $durationMs,
                ]);
                return null;
            }

            if (! isset($body['items'])) {
                $body['items'] = $items;
            }

            // Consistency check on returned student_id if present
            if (! empty($body['student_id']) && $studentId !== 'unknown' && (string) $body['student_id'] !== (string) $studentId) {
                Log::warning('DailyPlanAiClient: Student ID mismatch in AI response', [
                    'correlation_id' => $correlationId,
                    'expected' => $studentId,
                    'actual' => $body['student_id'],
                ]);
            }

            Log::info('DailyPlanAiClient: Daily plan successfully received from AI service', [
                'correlation_id' => $correlationId,
                'items_count' => count($body['items']),
                'duration_ms' => $durationMs,
            ]);

            return $body;
        } catch (ConnectionException $e) {
            $durationMs = round((microtime(true) - $startTime) * 1000, 2);
            Log::warning('DailyPlanAiClient: Connection timeout or unreachable host', [
                'correlation_id' => $correlationId,
                'duration_ms' => $durationMs,
                'endpoint' => $endpoint,
            ]);
            return null;
        } catch (Exception $e) {
            $durationMs = round((microtime(true) - $startTime) * 1000, 2);
            Log::warning('DailyPlanAiClient: Generation call failed', [
                'correlation_id' => $correlationId,
                'duration_ms' => $durationMs,
                'message' => $e->getMessage(),
            ]);
            return null;
        }
    }
}
