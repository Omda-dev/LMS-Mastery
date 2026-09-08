<?php

namespace App\Services\Chatbot;

use App\Contracts\Repositories\Chatbot\AiDocumentRepositoryInterface;
use App\Models\AiDocument;
use Illuminate\Validation\ValidationException;

class AiDocumentService
{
    public function __construct(
        private readonly AiDocumentRepositoryInterface $documents,
    ) {
    }

    public function create(array $data): AiDocument
    {
        $existing = $this->documents->findByHash($data['file_hash'] ?? '');

        if ($existing) {
            throw ValidationException::withMessages([
                'file_hash' => [
                    'This document has already been indexed.',
                ],
            ]);
        }

        return $this->documents->create([
            ...$data,
            'status' => $data['status'] ?? 'pending',
        ]);
    }
}