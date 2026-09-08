<?php

namespace App\Http\Controllers\Api\Chatbot;

use App\Actions\Chatbot\AskChatbot;
use App\Actions\Chatbot\StoreChatbotMessage;
use App\Http\Controllers\Controller;
use App\Http\Requests\Chatbot\StoreThreadMessageRequest;
use App\Services\Chatbot\ChatbotService;
use Illuminate\Http\JsonResponse;

class ChatbotController extends Controller
{
    public function __construct(
        private readonly ChatbotService $chatbotService,
    ) {
    }

    public function index(string $thread): JsonResponse
    {
        $messages = $this->chatbotService->getMessages(request()->user(), $thread);

        return $this->success($messages->map(fn ($message) => [
            'thread_id' => $message->thread_id,
            'student_id' => $message->student_id,
            'group_id' => $message->group_id,
            'content' => collect($message->messages)
                ->first(fn ($entry) => ($entry['role'] ?? null) === 'user')['content']
                ?? collect($message->messages)->last()['content'] ?? null,
            'messages' => $message->messages,
            'created_at' => $message->created_at?->toISOString(),
        ])->values()->all());
    }

    public function store(string $thread, StoreThreadMessageRequest $request, AskChatbot $action): JsonResponse
    {
        $user = $request->user();
        $result = $action->handle($user, $thread, $request->input('message'));

        return $this->success([
            'thread_id' => $result['thread_id'],
            'answer' => $result['answer'],
            'citations' => $result['citations'] ?? [],
            'refused' => $result['refused'] ?? false,
            'refusal_category' => $result['refusal_category'] ?? null,
        ], 'Chat response generated successfully', 201);
    }
}
