<?php

namespace App\Actions\Chatbot;

use App\Models\ChatLog;

class LogChatbotInteraction
{
    public function handle(array $data): ChatLog
    {
        return ChatLog::query()->create($data);
    }
}
