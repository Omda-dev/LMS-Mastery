<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ChatbotService
{
    /**
     * @param  array{student_id?: mixed, thread_id?: mixed, group_id?: mixed, diploma_id?: mixed, message: string}  $payload
     * @return array{ok: bool, status: int, data: array<string, mixed>, message: string}
     */
    public function send(array $payload): array
    {
        $baseUrl = rtrim((string) config('services.chatbot.base_url'), '/');
        if ($baseUrl === '') {
            return [
                'ok' => false,
                'status' => 502,
                'data' => [],
                'message' => 'The chatbot service URL is not configured.',
            ];
        }
        $url = $baseUrl.'/chat';

        try {
            $response = Http::timeout(180)
                ->acceptJson()
                ->asJson()
                ->post($url, $payload);
        } catch (ConnectionException $exception) {
            Log::error('Chatbot connection failed.', [
                'url' => $url,
                'error' => $exception->getMessage(),
            ]);

            return [
                'ok' => false,
                'status' => 502,
                'data' => [],
                'message' => 'The chatbot service is unavailable.',
            ];
        }

        if (! $response->successful()) {
            Log::warning('Chatbot returned a non-success status.', [
                'url' => $url,
                'status' => $response->status(),
                'body' => $response->body(),
            ]);

            return [
                'ok' => false,
                'status' => $response->serverError() ? 502 : $response->status(),
                'data' => [],
                'message' => 'The chatbot service could not process the message.',
            ];
        }

        $data = $response->json();

        return [
            'ok' => true,
            'status' => $response->status(),
            'data' => is_array($data) ? $data : ['response' => $response->body()],
            'message' => 'Chat response received.',
        ];
    }
}
