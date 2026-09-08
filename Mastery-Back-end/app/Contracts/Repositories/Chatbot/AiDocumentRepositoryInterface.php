<?php

namespace App\Contracts\Repositories\Chatbot;

use App\Models\AiDocument;

interface AiDocumentRepositoryInterface
{
    public function create(array $data): AiDocument;

    public function findByHash(string $fileHash): ?AiDocument;

    public function findById(string $id): ?AiDocument;
}