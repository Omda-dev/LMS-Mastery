<?php

namespace App\Repositories\Chatbot;

use App\Contracts\Repositories\Chatbot\AiDocumentRepositoryInterface;
use App\Models\AiDocument;

class AiDocumentRepository implements AiDocumentRepositoryInterface
{
    public function create(array $data): AiDocument
    {
        return AiDocument::query()->create($data);
    }

    public function findByHash(string $fileHash): ?AiDocument
    {
        return AiDocument::query()
            ->where('file_hash', $fileHash)
            ->first();
    }

    public function findById(string $id): ?AiDocument
    {
        return AiDocument::query()->find($id);
    }
}