<?php

namespace App\Services\Chatbot;

use App\Contracts\Chatbot\EmbeddingClientInterface;
use Illuminate\Support\Facades\Http;

class LocalEmbeddingClient implements EmbeddingClientInterface
{
    public function isAvailable(): bool
    {
        return (bool) config('chatbot.enabled', false);
    }

    public function embed(string $text): array
    {
        if (! $this->isAvailable() || $text === '') {
            return [];
        }

        $response = Http::timeout((int) config('chatbot.timeout', 180))->acceptJson()->post(
            rtrim((string) config('chatbot.base_url'), '/').'/embed',
            ['input' => $text, 'model' => config('chatbot.embedding_model')]
        );

        if (! $response->successful()) {
            return [];
        }

        $data = $response->json('data', []);
        $vector = $data[0]['embedding'] ?? [];

        return is_array($vector) ? $vector : [];
    }
}
