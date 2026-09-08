<?php

namespace App\Actions\Chatbot;

use App\Models\ChatMessage;
use App\Models\User;
use App\Services\Chatbot\ChatbotService;

class StoreChatbotMessage
{
    public function __construct(
        private readonly ChatbotService $service,
    ) {
    }

    public function handle(User $user, string $threadId, array $payload): ChatMessage
    {
        return $this->service->storeMessage($user, $threadId, $payload);
    }
}
