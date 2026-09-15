<?php

namespace App\Services\Chatbot;

use App\Contracts\Chatbot\ChatbotClientInterface;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class LocalChatbotClient implements ChatbotClientInterface
{
    public function isAvailable(): bool
    {
        return (bool) config('chatbot.enabled', false);
    }

    public function chat(array $payload): array
    {
        if (! $this->isAvailable()) {
            throw new RuntimeException('Chatbot provider is disabled.');
        }

        $baseUrl = rtrim((string) config('chatbot.base_url'), '/');
        $url = $baseUrl !== '' ? $baseUrl.'/chat' : '/chat';

        $response = Http::timeout((int) config('chatbot.timeout', 180))
            ->acceptJson()
            ->post($url, $payload + [
                'model' => config('chatbot.model'),
                'max_tokens' => config('chatbot.max_tokens'),
            ]);

        if (! $response->successful()) {
            throw new RuntimeException('Chatbot provider returned '.$response->status());
        }

        $body = $response->json();

        return is_array($body) ? $body : ['answer' => (string) $response->body()];
    }
}
