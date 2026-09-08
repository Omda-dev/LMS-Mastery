<?php

namespace App\Services\Chatbot;

use App\Contracts\Chatbot\ChatbotClientInterface;

class NullChatbotClient implements ChatbotClientInterface
{
    public function chat(array $payload): array
    {
        return [
            'answer' => null,
            'refusal_category' => 'ai_unavailable',
            'message' => 'The assistant is temporarily unavailable.',
        ];
    }

    public function isAvailable(): bool
    {
        return false;
    }
}
