<?php

namespace App\Actions\Chatbot;

use App\Models\User;
use App\Services\Chatbot\ChatbotService;

class AskChatbot
{
    public function __construct(
        private readonly ChatbotService $service,
    ) {
    }

    public function handle(User $user, string $threadId, string $message): array
    {
        return $this->service->ask($user, $threadId, $message);
    }
}
