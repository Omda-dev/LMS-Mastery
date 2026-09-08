<?php

namespace App\Contracts\Chatbot;

interface ChatbotClientInterface
{
    public function chat(array $payload): array;

    public function isAvailable(): bool;
}
