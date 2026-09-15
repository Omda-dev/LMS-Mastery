<?php

namespace App\Http\Controllers\Api\Chatbot;

use App\Enums\RoleEnum;
use App\Http\Controllers\Controller;
use App\Models\ChatLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ChatbotTelemetryController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless(
            $user && $user->hasAnyRole([
                RoleEnum::ACADEMIC_ADMINISTRATOR->value,
                RoleEnum::SYSTEM_ADMINISTRATOR->value,
                RoleEnum::ADMINISTRATOR->value,
                RoleEnum::INSTRUCTOR->value,
                RoleEnum::CONTENT_REVIEWER->value,
            ]),
            403,
            'Unauthorized to access AI telemetry.'
        );

        $validated = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'outcome' => ['nullable', 'string', 'max:32'],
            'thread_id' => ['nullable', 'string'],
            'student_id' => ['nullable', 'string'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = ChatLog::query()
            ->when($validated['from'] ?? null, fn ($q, $from) => $q->where('created_at', '>=', $from))
            ->when($validated['to'] ?? null, fn ($q, $to) => $q->where('created_at', '<=', $to))
            ->when($validated['outcome'] ?? null, fn ($q, $outcome) => $q->where('outcome', $outcome))
            ->when($validated['thread_id'] ?? null, fn ($q, $threadId) => $q->where('thread_id', $threadId))
            ->when($validated['student_id'] ?? null, fn ($q, $studentId) => $q->where('student_id', $studentId))
            ->latest('created_at');

        $perPage = (int) ($validated['per_page'] ?? 25);
        $logs = $query->paginate($perPage);

        return $this->success([
            'items' => $logs->getCollection()->map(fn (ChatLog $log) => [
                'id' => $log->id,
                'request_id' => $log->request_id,
                'student_id' => $log->student_id,
                'thread_id' => $log->thread_id,
                'model_version' => $log->model_version,
                'token_count' => $log->token_count,
                'latency_ms' => $log->latency_ms,
                'k_retrieval' => $log->k_retrieval,
                'whether_cited' => $log->whether_cited,
                'cited_material_ids' => $log->cited_material_ids,
                'outcome' => $log->outcome,
                'created_at' => $log->created_at?->toISOString(),
            ])->values(),
            'meta' => [
                'current_page' => $logs->currentPage(),
                'last_page' => $logs->lastPage(),
                'per_page' => $logs->perPage(),
                'total' => $logs->total(),
            ],
        ], 'AI Telemetry retrieved successfully');
    }
}
