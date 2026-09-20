<?php

namespace App\Http\Controllers;

use App\Enums\RoleEnum;
use App\Http\Requests\SendChatMessageRequest;
use App\Models\ChatLog;
use App\Models\ChatMessage;
use App\Models\LearningMaterial;
use App\Models\StudentProgress;
use App\Services\ChatbotService;
use App\Services\PlatformSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class ChatController extends Controller
{
    public function __construct(
        private readonly ChatbotService $chatbot,
        private readonly PlatformSettings $settings,
    ) {
    }

    public function store(SendChatMessageRequest $request): JsonResponse
    {
        if (! $this->settings->enabled('ai_enabled')) {
            return $this->error('The AI assistant is temporarily disabled by platform settings.', 503);
        }

        $user = $request->user();
        $student = $user->resolveStudentProfile();
        $placement = $student->chatPlacement();
        if (! $student->hasChatPlacement()) {
            return $this->error('You must be assigned to a diploma and group before using the Diploma Assistant.', 403);
        }
        $validated = $request->validated();
        $message = $validated['message'];
        $studentId = $student->id;

        $diplomaSlug = Str::slug($placement['diploma_name'] ?? '', '_');
        $groupName = $placement['group_name'] ?? 'group_001';

        $targetGroupId = (string) ($placement['group_id'] ?? '');
        $targetGroupName = $placement['group_name'] ?? $targetGroupId;

        if ($diplomaSlug !== '') {
            $syncProgress = function (string $stId, string $grpId) use ($diplomaSlug) {
                $stId = trim($stId);
                $grpId = trim($grpId);
                if ($stId === '' || $grpId === '') {
                    return;
                }
                $existingProgress = StudentProgress::query()
                    ->where('student_id', $stId)
                    ->where('group_id', $grpId)
                    ->first();
                try {
                    StudentProgress::query()->updateOrCreate(
                        ['student_id' => $stId, 'group_id' => $grpId],
                        [
                            'diploma_id' => $diplomaSlug,
                            'current_module' => $existingProgress?->current_module ?? 1,
                            'current_session' => $existingProgress?->current_session ?? 1,
                            'status' => $existingProgress?->status ?? 'enrolled',
                        ]
                    );
                } catch (\Illuminate\Database\QueryException $e) {
                    if ($e->getCode() === '23505' || str_contains($e->getMessage(), '23505') || str_contains($e->getMessage(), 'unique constraint')) {
                        StudentProgress::query()
                            ->where('student_id', $stId)
                            ->where('group_id', $grpId)
                            ->update([
                                'diploma_id' => $diplomaSlug,
                            ]);
                    } else {
                        throw $e;
                    }
                }
            };

            if ($targetGroupId !== '') {
                $syncProgress((string) $studentId, $targetGroupId);
            }
            if ($targetGroupName !== '' && $targetGroupName !== $targetGroupId) {
                $syncProgress((string) $studentId, $targetGroupName);
            }

            if ($student->external_id) {
                $extId = trim((string) $student->external_id);
                if ($extId !== '' && strtolower($extId) !== strtolower(trim((string) $studentId))) {
                    if ($targetGroupId !== '') {
                        $syncProgress($extId, $targetGroupId);
                    }
                    if ($targetGroupName !== '' && $targetGroupName !== $targetGroupId) {
                        $syncProgress($extId, $targetGroupName);
                    }
                }
            }
        }

        $payload = [
            'student_id' => (string) $studentId,
            'thread_id' => $validated['thread_id'] ?? null,
            'group_id' => $groupName,
            'diploma_id' => $diplomaSlug ?: $placement['diploma_id'],
            'group_name' => $groupName,
            'diploma_name' => $placement['diploma_name'],
            'group' => $groupName,
            'diploma' => $placement['diploma_name'],
            'message' => $message,
        ];

        $startedAt = microtime(true);
        $result = $this->chatbot->send($payload);
        $latencyMs = (microtime(true) - $startedAt) * 1000;

        if (! $result['ok']) {
            return $this->error($result['message'], $result['status']);
        }

        if ($studentId) {
            ChatMessage::query()->create([
                'student_id' => $studentId,
                'group_id' => $payload['group_id'],
                'role' => 'user',
                'content' => $message,
            ]);

            $reply = $result['data']['output']
                ?? $result['data']['response']
                ?? $result['data']['reply']
                ?? $result['data']['message']
                ?? $result['data']['answer']
                ?? $result['data']['text']
                ?? json_encode($result['data']);

            ChatMessage::query()->create([
                'student_id' => $studentId,
                'group_id' => $payload['group_id'],
                'role' => 'assistant',
                'content' => is_string($reply) ? $reply : json_encode($reply),
            ]);

            ChatLog::query()->create([
                'student_id' => $studentId,
                'model_version' => $result['data']['model_version'] ?? $result['data']['model'] ?? null,
                'token_count' => $result['data']['token_count'] ?? $result['data']['tokens'] ?? null,
                'latency_ms' => $result['data']['latency_ms'] ?? $latencyMs,
                'cited_material_ids' => $this->citedMaterialIds($result['data']),
                'prompt' => $message,
                'response' => is_string($reply) ? $reply : json_encode($reply),
            ]);
        }

        $payloadData = is_array($result['data']) ? $result['data'] : ['output' => $result['data']];
        $reply = $payloadData['output']
            ?? $payloadData['response']
            ?? $payloadData['reply']
            ?? $payloadData['answer']
            ?? $payloadData['text']
            ?? $payloadData['message']
            ?? null;

        if (! is_string($reply) && $reply !== null) {
            $reply = json_encode($reply);
        }

        $materialIds = $this->citedMaterialIds($payloadData) ?? [];
        $materialRecordIds = array_values(array_filter(
            $materialIds,
            static fn (string $value): bool => Str::isUuid($value) || ctype_digit($value)
        ));
        $rawMaterialNames = array_values(array_diff($materialIds, $materialRecordIds));

        // The AI service returns a compound label: "Module 1 — Session 1 Deck —
        // file.pdf". The filename is the last part, and that is what matches
        // learning_materials.
        $extractFilename = static function (string $label): string {
            if (str_contains($label, ' — ')) {
                $parts = explode(' — ', $label);

                return trim((string) array_pop($parts));
            }

            return trim(basename($label));
        };

        $cleanMaterialNames = array_values(array_unique(array_filter(
            array_map($extractFilename, $rawMaterialNames)
        )));
        $allSearchNames = array_values(array_unique(
            array_merge($rawMaterialNames, $cleanMaterialNames)
        ));

        $placementDiplomaId = $placement['diploma_id'] ?? null;
        $placementGroupId = $placement['group_id'] ?? null;

        $dbMaterials = $materialIds === [] ? collect() : LearningMaterial::query()
            ->where(function ($query) use ($materialRecordIds, $allSearchNames): void {
                if ($materialRecordIds !== []) {
                    $query->whereIn('id', $materialRecordIds);
                }
                if ($allSearchNames !== []) {
                    $method = $materialRecordIds === [] ? 'whereIn' : 'orWhereIn';
                    $query->{$method}('name', $allSearchNames)
                        ->orWhereIn('original_name', $allSearchNames);
                }
            })
            ->whereIn('status', ['indexed', 'published'])
            ->when(
                $placementDiplomaId,
                fn ($query) => $query->where('diploma_node_id', $placementDiplomaId),
            )
            ->where(function ($query) use ($placementGroupId): void {
                $query->whereNull('group_id');
                if ($placementGroupId) {
                    $query->orWhere('group_id', $placementGroupId);
                }
            })
            ->get();

        $sources = collect($materialIds)
            ->map(function (string $rawCitation) use ($dbMaterials, $extractFilename) {
                $cleanName = $extractFilename($rawCitation);

                $matched = $dbMaterials->first(
                    fn ($material) => (string) $material->id === $rawCitation
                        || strtolower((string) $material->name) === strtolower($cleanName)
                        || strtolower((string) $material->original_name) === strtolower($cleanName)
                        || strtolower((string) $material->name) === strtolower($rawCitation)
                );

                if ($matched) {
                    return [
                        'id' => (string) $matched->id,
                        'title' => $matched->name,
                        'url' => '/api/materials/'.$matched->id.'/download',
                    ];
                }

                return [
                    'id' => md5($rawCitation),
                    'title' => $cleanName !== '' ? $cleanName : $rawCitation,
                    'url' => '#',
                ];
            })
            ->unique('title')
            ->values()
            ->all();

        return $this->success([
            ...$payloadData,
            'output' => $payloadData['output'] ?? $reply,
            'reply' => $reply,
            'sources' => $sources,
        ]);
    }

    public function history(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user !== null, 401);
        abort_unless($user->hasRole(RoleEnum::STUDENT->value), 403);

        $studentId = $user->resolveStudentProfile()->id;

        $messages = ChatMessage::query()
            ->where('student_id', $studentId)
            ->latest()
            ->paginate(max(1, min((int) $request->integer('per_page', 20), 100)));

        return $this->success([
            'items' => collect($messages->items())->map(fn (ChatMessage $message) => [
                'id' => $message->id,
                'student_id' => $message->student_id,
                'group_id' => $message->group_id,
                'role' => $message->role,
                'content' => $message->content,
                'created_at' => $message->created_at?->toISOString(),
            ])->values(),
            'meta' => [
                'current_page' => $messages->currentPage(),
                'last_page' => $messages->lastPage(),
                'per_page' => $messages->perPage(),
                'total' => $messages->total(),
            ],
        ], 'Chat history retrieved successfully');
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<string>|null
     */
    private function citedMaterialIds(array $data): ?array
    {
        $citations = $data['cited_material_ids']
            ?? $data['citations']
            ?? $data['sources']
            ?? null;

        if ($citations === null || $citations === '') {
            return null;
        }

        if (is_string($citations)) {
            $decoded = json_decode($citations, true);
            $citations = json_last_error() === JSON_ERROR_NONE && is_array($decoded)
                ? $decoded
                : [$citations];
        }

        if (! is_array($citations)) {
            return [(string) $citations];
        }

        return array_values(array_filter(array_map(
            static function (mixed $item): ?string {
                if (is_scalar($item) && $item !== '') {
                    return (string) $item;
                }
                if (is_array($item)) {
                    $value = $item['material_id'] ?? $item['id'] ?? $item['title'] ?? $item['name'] ?? null;

                    return is_scalar($value) && $value !== '' ? (string) $value : null;
                }

                return null;
            },
            $citations
        )));
    }

}
