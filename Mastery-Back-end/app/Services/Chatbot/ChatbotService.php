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
use RuntimeException;

class ChatbotService
{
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
            'session_id' => $data['session_id'] ?? (string) str()->uuid(),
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
            ->get();
    }

    public function ask(User $user, string $threadId, string $message): array
    {
        $thread = $this->threadFor($user, $threadId);
        if (! $thread) {
            throw new RuntimeException('Thread not found or not accessible.');
        }

        $student = $user->resolveStudentProfile();
        $context = $this->retrieval->retrieveForStudent($student, $message);
        $prompt = $this->buildPrompt($message, $context);

        $startedAt = microtime(true);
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
        } catch (\Throwable $exception) {
            Log::warning('Chatbot AI provider failed.', ['student_id' => $student->id, 'thread_id' => $threadId, 'message' => $exception->getMessage()]);

            $this->recordRefusal($student->id, $threadId, 'ai_unavailable', $message, ['error' => 'ai_unavailable']);

            return [
                'thread_id' => $threadId,
                'answer' => 'The assistant is temporarily unavailable.',
                'citations' => [],
                'refused' => true,
                'refusal_category' => 'ai_unavailable',
            ];
        }

        $answer = (string) ($response['answer'] ?? $response['reply'] ?? $response['message'] ?? '');
        $citations = $response['citations'] ?? [];
        $refused = (bool) ($response['refused'] ?? false);
        $category = $response['refusal_category'] ?? null;
        $latency = (microtime(true) - $startedAt) * 1000;

        ChatMessage::query()->create([
            'student_id' => $student->id,
            'thread_id' => $threadId,
            'group_id' => $thread->group_id,
            'messages' => [
                ['role' => 'user', 'content' => $message],
                ['role' => 'assistant', 'content' => $answer],
            ],
        ]);

        ChatLog::query()->create([
            'student_id' => $student->id,
            'thread_id' => $threadId,
            'model_version' => $response['model_version'] ?? config('chatbot.model'),
            'token_count' => $response['token_count'] ?? null,
            'latency_ms' => $latency,
            'k_retrieval' => count($context),
            'whether_cited' => ! empty($citations),
            'cited_material_ids' => $citations,
        ]);

        return [
            'thread_id' => $threadId,
            'answer' => $answer,
            'citations' => $citations,
            'refused' => $refused,
            'refusal_category' => $category,
        ];
    }

    private function buildPrompt(string $message, array $context): string
    {
        $blocks = [
            'System: Answer only using the retrieved context. Do not invent citations or use general knowledge when no permitted material is available.',
            'User question: '.$message,
        ];

        if ($context !== []) {
            $blocks[] = 'Retrieved context:\n'.collect($context)->map(fn ($item) => ($item['content'] ?? '') )->implode("\n---\n");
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

