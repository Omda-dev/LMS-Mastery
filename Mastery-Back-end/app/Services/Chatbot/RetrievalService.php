<?php

namespace App\Services\Chatbot;

use App\Models\AiDocument;
use App\Models\Student;

class RetrievalService
{
    public function retrieveForStudent(Student $student, string $query, int $limit = 5): array
    {
        $documents = AiDocument::query()
            ->where('status', 'released')
            ->whereNotNull('content')
            ->when($query !== '', function ($builder) use ($query): void {
                $builder->where('content', 'ilike', '%'.$query.'%');
            })
            ->latest('updated_at')
            ->limit($limit)
            ->get(['id', 'content', 'source_file', 'metadata']);

        return $documents->map(fn (AiDocument $document): array => [
            'document_id' => $document->id,
            'content' => $document->content,
            'source_file' => $document->source_file,
            'metadata' => $document->metadata ?? [],
        ])->all();
    }
}
