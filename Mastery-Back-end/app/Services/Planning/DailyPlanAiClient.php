<?php

namespace App\Services\Planning;

use Exception;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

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
            return null;
        }

        $baseUrl = rtrim((string) config('daily_plan.base_url', 'http://127.0.0.1:8001'), '/');
        $endpoint = $baseUrl . '/api/daily-plan/generate';
        $timeout = (int) config('daily_plan.timeout', 30);

        try {
            $response = Http::timeout($timeout)
                ->acceptJson()
                ->post($endpoint, $context);

            if (! $response->successful()) {
                Log::warning('DailyPlanAiClient: Upstream returned non-success status', [
                    'status' => $response->status(),
                ]);
                return null;
            }

            $body = $response->json();
            if (! is_array($body) || ! isset($body['items']) || ! is_array($body['items'])) {
                Log::warning('DailyPlanAiClient: Upstream response missing required items array structure');
                return null;
            }

            return $body;
        } catch (ConnectionException $e) {
            Log::warning('DailyPlanAiClient: Connection timeout or unreachable host');
            return null;
        } catch (Exception $e) {
            Log::warning('DailyPlanAiClient: Generation call failed', [
                'message' => $e->getMessage(),
            ]);
            return null;
        }
    }
}
