<?php

namespace App\Actions\Chatbot;

use App\Models\BreakLog;

class LogChatbotRefusal
{
    public function handle(array $data): BreakLog
    {
        return BreakLog::query()->create($data);
    }
}
