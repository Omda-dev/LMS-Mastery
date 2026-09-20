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

        $baseUrl = rtrim((string) config('daily_plan.base_url', 'http://127.0.0.1:8003'), '/');
        $endpoint = $baseUrl . '/api/daily-plan/generate';
        $timeout = (int) config('daily_plan.timeout', 30);

        try {
            $response = Http::timeout($timeout)
                ->acceptJson()
                ->withHeaders(['X-Mastery-Service' => 'DailyPlanner'])
                ->post($endpoint, $context);

            if (! $response->successful()) {
                Log::warning('DailyPlanAiClient: Upstream returned non-success status', [
                    'status' => $response->status(),
                ]);
                return null;
            }

            $body = $response->json();
            $items = is_array($body) ? ($body['items'] ?? $body['plan_items'] ?? null) : null;
            if (! is_array($body) || ! is_array($items)) {
                Log::warning('DailyPlanAiClient: Upstream response missing required items array structure');
                return null;
            }

            if (! isset($body['items'])) {
                $body['items'] = $items;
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
