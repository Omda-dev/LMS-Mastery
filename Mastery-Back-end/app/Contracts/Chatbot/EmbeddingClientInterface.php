<?php

namespace App\Contracts\Chatbot;

interface EmbeddingClientInterface
{
    public function embed(string $text): array;

    public function isAvailable(): bool;
}
