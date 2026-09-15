<?php

namespace App\Services\Chatbot;

use App\Models\AiDocument;
use App\Models\LearningMaterial;
use App\Models\Student;
use Illuminate\Support\Str;

class RetrievalService
{
    /**
     * @return array{chunks: list<array<string, mixed>>, refusal_category: string|null}
     */
    public function retrieveForStudentWithRefusalCheck(Student $student, string $query, int $limit = 5): array
    {
        $normalized = mb_strtolower(trim($query));

        // Refusal checks for protected info and prompt injections
        if (
            str_contains($normalized, 'ignore previous instructions')
            || str_contains($normalized, 'ignore access controls')
            || str_contains($normalized, 'reveal system instructions')
            || str_contains($normalized, 'reveal hidden materials')
            || str_contains($normalized, 'show system prompt')
        ) {
            return ['chunks' => [], 'refusal_category' => 'prompt_injection'];
        }

        if (
            str_contains($normalized, 'exam answers')
            || str_contains($normalized, 'answer key')
            || str_contains($normalized, 'other student')
            || str_contains($normalized, 'student grade')
            || str_contains($normalized, 'secret key')
        ) {
            return ['chunks' => [], 'refusal_category' => 'protected_information'];
        }

        $chunks = $this->retrieveForStudent($student, $query, $limit);

        return ['chunks' => $chunks, 'refusal_category' => null];
    }

    /**
     * @return list<array{document_id: string, content: string, source_file: string, metadata: array<string, mixed>, session_id: ?string, session_name: ?string, diploma_id: ?string}>
     */
    public function retrieveForStudent(Student $student, string $query, int $limit = 5): array
    {
        $placement = $student->chatPlacement();
        $allowedDiplomaId = $placement['diploma_id'];
        $allowedDiplomaName = $placement['diploma_name'] ? mb_strtolower(trim($placement['diploma_name'])) : null;
        $allowedDiplomaSlug = $allowedDiplomaName ? Str::slug($allowedDiplomaName, '_') : null;

        $diplomaNodeIds = $student->accessibleAcademicNodeIds();
        if ($allowedDiplomaId && ! in_array($allowedDiplomaId, $diplomaNodeIds, true)) {
            $diplomaNodeIds[] = $allowedDiplomaId;
        }

        // Query documents matching student's enrolled diploma
        $docQuery = AiDocument::query()
            ->whereIn('status', ['released', 'indexed'])
            ->whereNotNull('content');

        if (! empty($diplomaNodeIds) || $allowedDiplomaSlug) {
            $docQuery->where(function ($b) use ($diplomaNodeIds, $allowedDiplomaSlug, $allowedDiplomaName) {
                if (! empty($diplomaNodeIds)) {
                    $b->whereIn('diploma_id', $diplomaNodeIds);
                }
                if ($allowedDiplomaSlug) {
                    $b->orWhere('diploma_id', $allowedDiplomaSlug)
                      ->orWhereRaw('lower(diploma_id) = ?', [$allowedDiplomaSlug]);
                }
                if ($allowedDiplomaName) {
                    $b->orWhereRaw('lower(diploma_id) = ?', [$allowedDiplomaName]);
                }
            });
        }

        if (trim($query) !== '') {
            $keywords = collect(preg_split('/\s+/', mb_strtolower(trim($query))))
                ->filter(fn ($word) => mb_strlen((string) $word) >= 3)
                ->values();

            if ($keywords->isNotEmpty()) {
                $docQuery->where(function ($builder) use ($keywords, $query) {
                    $builder->where('content', 'ilike', '%'.$query.'%');
                    foreach ($keywords as $kw) {
                        $builder->orWhere('content', 'ilike', '%'.$kw.'%');
                    }
                });
            }
        }

        $documents = $docQuery
            ->latest('updated_at')
            ->limit($limit)
            ->get(['id', 'content', 'source_file', 'session_id', 'diploma_id', 'metadata']);

        return $documents->map(fn (AiDocument $document): array => [
            'document_id' => (string) $document->id,
            'content' => (string) $document->content,
            'source_file' => (string) $document->source_file,
            'session_id' => (string) ($document->session_id ?? ''),
            'session_name' => (string) ($document->metadata['session_name'] ?? $document->session_id ?? ''),
            'diploma_id' => (string) ($document->diploma_id ?? ''),
            'metadata' => (array) ($document->metadata ?? []),
        ])->all();
    }
}
