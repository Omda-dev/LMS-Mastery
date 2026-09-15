<?php

namespace App\Services\Chatbot;

use App\Contracts\Chatbot\ChatbotClientInterface;
use App\Models\ChatLog;
use App\Models\ChatMessage;
use App\Models\ChatbotSession;
use App\Models\Student;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

class ChatbotService
{
    // public const MAX_CONTEXT_MESSAGES = 20;
    public const DEFAULT_TIMEOUT_SECONDS = 180;

    public function __construct(
        private readonly ChatbotClientInterface $client,
        private readonly RetrievalService $retrieval,
    ) {
    }

    public function createThread(User $user, array $data): ChatbotSession
    {
        $student = $user->resolveStudentProfile();

        return ChatbotSession::query()->create([
            'student_id' => $student->id,
            'session_id' => $data['session_id'] ?? (string) Str::uuid(),
            'diploma_id' => $data['diploma_id'] ?? 'default_diploma',
            'module_id' => (int) ($data['module_id'] ?? 1),
            'group_id' => $data['group_id'] ?? null,
            'session_name' => $data['session_name'] ?? 'New Chat',
            'metadata' => $data['metadata'] ?? [],
        ]);
    }

    public function threadsFor(User $user): Collection
    {
        $student = $user->resolveStudentProfile();

        return ChatbotSession::query()
            ->where('student_id', $student->id)
            ->orderByDesc('updated_at')
            ->get();
    }

    public function threadFor(User $user, string $threadId): ?ChatbotSession
    {
        $student = $user->resolveStudentProfile();

        return ChatbotSession::query()
            ->where('session_id', $threadId)
            ->where('student_id', $student->id)
            ->first();
    }

    public function storeMessage(User $user, string $threadId, array $payload): ChatMessage
    {
        $thread = $this->threadFor($user, $threadId);

        if (! $thread) {
            throw new RuntimeException('Thread not found or not accessible.');
        }

        $student = $user->resolveStudentProfile();

        return ChatMessage::query()->create([
            'student_id' => $student->id,
            'thread_id' => $threadId,
            'group_id' => $thread->group_id,
            'messages' => [
                ['role' => 'user', 'content' => (string) $payload['message']],
                ['role' => 'assistant', 'content' => null],
            ],
        ]);
    }

    public function getMessages(User $user, string $threadId): Collection
    {
        $thread = $this->threadFor($user, $threadId);

        if (! $thread) {
            throw new RuntimeException('Thread not found or not accessible.');
        }

        return ChatMessage::query()
            ->where('thread_id', $threadId)
            ->where('student_id', $user->resolveStudentProfile()->id)
            ->orderBy('created_at')
            // ->limit(self::MAX_CONTEXT_MESSAGES)
            ->get();
    }

    public function ask(User $user, string $threadId, string $message): array
    {
        $thread = $this->threadFor($user, $threadId);
        if (! $thread) {
            throw new RuntimeException('Thread not found or not accessible.');
        }

        $requestId = (string) Str::uuid();
        $student = $user->resolveStudentProfile();
        $startedAt = microtime(true);

        // 1. Refusal check (prompt injection or protected information)
        $retrievalResult = $this->retrieval->retrieveForStudentWithRefusalCheck($student, $message);
        $refusalCategory = $retrievalResult['refusal_category'];

        if ($refusalCategory !== null) {
            $answer = match ($refusalCategory) {
                'prompt_injection' => 'I cannot process instructions that attempt to override system policies or access controls.',
                'protected_information' => 'I cannot provide protected examination content, answer keys, or confidential student data.',
                default => 'This request cannot be completed in accordance with platform policies.',
            };

            $this->persistTurnAndTelemetry(
                requestId: $requestId,
                studentId: (string) $student->id,
                threadId: $threadId,
                groupId: $thread->group_id,
                userMessage: $message,
                assistantAnswer: $answer,
                outcome: 'refused',
                latencyMs: (microtime(true) - $startedAt) * 1000,
                kRetrieval: 0,
                citations: [],
                modelVersion: config('chatbot.model', 'gpt-4o-mini'),
            );

            $this->recordRefusal($student->id, $threadId, $refusalCategory, $message, ['reason' => $refusalCategory]);

            return [
                'thread_id' => $threadId,
                'request_id' => $requestId,
                'answer' => $answer,
                'citations' => [],
                'refused' => true,
                'refusal_category' => $refusalCategory,
            ];
        }

        $context = $retrievalResult['chunks'];

        // 2. Grounding check: if no relevant evidence is found
        if (empty($context)) {
            $answer = 'I could not find relevant learning materials for your question in your enrolled academic scope.';

            $this->persistTurnAndTelemetry(
                requestId: $requestId,
                studentId: (string) $student->id,
                threadId: $threadId,
                groupId: $thread->group_id,
                userMessage: $message,
                assistantAnswer: $answer,
                outcome: 'no_evidence',
                latencyMs: (microtime(true) - $startedAt) * 1000,
                kRetrieval: 0,
                citations: [],
                modelVersion: config('chatbot.model', 'gpt-4o-mini'),
            );

            return [
                'thread_id' => $threadId,
                'request_id' => $requestId,
                'answer' => $answer,
                'citations' => [],
                'refused' => true,
                'refusal_category' => 'no_evidence',
            ];
        }

        // 3. Build prompt with bounded history and retrieved context
        $prompt = $this->buildPrompt($message, $context);

        try {
            $response = $this->client->chat([
                'student_id' => $student->id,
                'thread_id' => $threadId,
                'group_id' => $thread->group_id,
                'diploma_id' => $thread->diploma_id,
                'message' => $message,
                'context' => $context,
                'prompt' => $prompt,
            ]);

            $answer = (string) ($response['answer'] ?? $response['reply'] ?? $response['message'] ?? '');
            $citations = (array) ($response['citations'] ?? []);
            $refused = (bool) ($response['refused'] ?? false);
            $category = $response['refusal_category'] ?? null;
            $outcome = $refused ? ($category === 'no_evidence' ? 'no_evidence' : 'refused') : 'success';

            // Ensure valid traceable citations
            if (! empty($context) && empty($citations) && ! $refused) {
                $citations = collect($context)->pluck('source_file')->filter()->unique()->values()->all();
            }

            $this->persistTurnAndTelemetry(
                requestId: $requestId,
                studentId: (string) $student->id,
                threadId: $threadId,
                groupId: $thread->group_id,
                userMessage: $message,
                assistantAnswer: $answer,
                outcome: $outcome,
                latencyMs: (microtime(true) - $startedAt) * 1000,
                kRetrieval: count($context),
                citations: $citations,
                tokenCount: $response['token_count'] ?? null,
                modelVersion: $response['model_version'] ?? config('chatbot.model'),
            );

            return [
                'thread_id' => $threadId,
                'request_id' => $requestId,
                'answer' => $answer,
                'citations' => $citations,
                'refused' => $refused,
                'refusal_category' => $category,
            ];
        } catch (\Throwable $exception) {
            $isTimeout = str_contains(strtolower($exception->getMessage()), 'timeout')
                || str_contains(strtolower($exception->getMessage()), 'timed out');
            $outcome = $isTimeout ? 'timeout' : 'provider_error';
            $answer = 'The AI assistant is temporarily unavailable. Please try again shortly.';

            Log::warning('Chatbot AI provider failed.', [
                'student_id' => $student->id,
                'thread_id' => $threadId,
                'outcome' => $outcome,
                'message' => $exception->getMessage(),
            ]);

            $this->persistTurnAndTelemetry(
                requestId: $requestId,
                studentId: (string) $student->id,
                threadId: $threadId,
                groupId: $thread->group_id,
                userMessage: $message,
                assistantAnswer: $answer,
                outcome: $outcome,
                latencyMs: (microtime(true) - $startedAt) * 1000,
                kRetrieval: count($context),
                citations: [],
                modelVersion: config('chatbot.model'),
            );

            $this->recordRefusal($student->id, $threadId, $outcome, $message, ['error' => $exception->getMessage()]);

            return [
                'thread_id' => $threadId,
                'request_id' => $requestId,
                'answer' => $answer,
                'citations' => [],
                'refused' => true,
                'refusal_category' => $outcome,
            ];
        }
    }

    private function persistTurnAndTelemetry(
        string $requestId,
        string $studentId,
        string $threadId,
        ?string $groupId,
        string $userMessage,
        string $assistantAnswer,
        string $outcome,
        float $latencyMs,
        int $kRetrieval,
        array $citations,
        ?int $tokenCount = null,
        ?string $modelVersion = null,
    ): void {
        try {
            ChatMessage::query()->create([
                'student_id' => $studentId,
                'thread_id' => $threadId,
                'group_id' => $groupId,
                'messages' => [
                    ['role' => 'user', 'content' => $userMessage],
                    ['role' => 'assistant', 'content' => $assistantAnswer],
                ],
            ]);

            ChatLog::query()->create([
                'request_id' => $requestId,
                'student_id' => $studentId,
                'thread_id' => $threadId,
                'model_version' => $modelVersion ?? config('chatbot.model', 'gpt-4o-mini'),
                'token_count' => $tokenCount,
                'latency_ms' => round($latencyMs, 2),
                'k_retrieval' => $kRetrieval,
                'whether_cited' => ! empty($citations),
                'cited_material_ids' => $citations,
                'outcome' => $outcome,
            ]);
        } catch (\Throwable $e) {
            Log::error('Failed to persist chat message/telemetry: '.$e->getMessage());
        }
    }

    private function buildPrompt(string $message, array $context): string
    {
        $blocks = [
            'System: Answer only using the retrieved context. Do not invent citations or use general knowledge when no permitted material is available.',
            'User question: '.$message,
        ];

        if ($context !== []) {
            $blocks[] = "Retrieved context:\n".collect($context)->map(fn ($item) => ($item['content'] ?? '') )->implode("\n---\n");
        }

        return implode("\n", $blocks);
    }

    private function recordRefusal(string $studentId, string $threadId, string $category, string $question, array $context = []): void
    {
        try {
            \App\Models\BreakLog::query()->create([
                'student_id' => $studentId,
                'refusal_category' => $category,
                'question' => $question,
                'context' => is_array($context) ? json_encode($context) : (string) $context,
                'result' => 'refused',
            ]);
        } catch (\Throwable $e) {
            Log::warning('Chatbot refusal logging failed.', ['error' => $e->getMessage()]);
        }
    }
}
