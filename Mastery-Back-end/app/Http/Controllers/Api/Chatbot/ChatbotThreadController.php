<?php

namespace App\Http\Controllers\Api\Chatbot;

use App\Actions\Chatbot\CreateChatbotThread;
use App\Http\Controllers\Controller;
use App\Http\Requests\Chatbot\CreateThreadRequest;
use App\Models\ChatbotSession;
use App\Services\Chatbot\ChatbotService;
use Illuminate\Http\JsonResponse;

class ChatbotThreadController extends Controller
{
    public function __construct(
        private readonly ChatbotService $chatbotService,
    ) {
    }

    public function index(): JsonResponse
    {
        $threads = $this->chatbotService->threadsFor(request()->user());

        return $this->success($threads->map(fn (ChatbotSession $thread) => [
            'session_id' => $thread->session_id,
            'student_id' => $thread->student_id,
            'group_id' => $thread->group_id,
            'diploma_id' => $thread->diploma_id,
            'session_name' => $thread->session_name,
            'metadata' => $thread->metadata,
            'created_at' => $thread->created_at?->toISOString(),
            'updated_at' => $thread->updated_at?->toISOString(),
        ])->values()->all());
    }

    public function store(CreateThreadRequest $request, CreateChatbotThread $action): JsonResponse
    {
        $thread = $action->handle($request->user(), $request->validated());

        return $this->success([
            'session_id' => $thread->session_id,
            'student_id' => $thread->student_id,
            'group_id' => $thread->group_id,
            'diploma_id' => $thread->diploma_id,
            'session_name' => $thread->session_name,
            'metadata' => $thread->metadata,
        ], 'Chat thread created successfully', 201);
    }

    public function show(string $thread): JsonResponse
    {
        $threadModel = $this->chatbotService->threadFor(request()->user(), $thread);

        abort_if($threadModel === null, 403);

        return $this->success([
            'session_id' => $threadModel->session_id,
            'student_id' => $threadModel->student_id,
            'group_id' => $threadModel->group_id,
            'diploma_id' => $threadModel->diploma_id,
            'session_name' => $threadModel->session_name,
            'metadata' => $threadModel->metadata,
            'created_at' => $threadModel->created_at?->toISOString(),
            'updated_at' => $threadModel->updated_at?->toISOString(),
        ]);
    }
}
