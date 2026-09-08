<?php

namespace App\Actions\Chatbot;

use App\Models\ChatbotSession;
use App\Models\User;
use App\Services\Chatbot\ChatbotService;

class CreateChatbotThread
{
    public function __construct(
        private readonly ChatbotService $service,
    ) {
    }

    public function handle(User $user, array $data): ChatbotSession
    {
        return $this->service->createThread($user, $data);
    }
}
