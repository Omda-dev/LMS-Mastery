<?php

namespace App\Actions\Chatbot;

use App\Models\AiDocument;
use App\Services\Chatbot\AiDocumentService;

class CreateAiDocument
{
    public function __construct(
        private readonly AiDocumentService $service,
    ) {
    }

    public function handle(array $data): AiDocument
    {
        return $this->service->create($data);
    }
}