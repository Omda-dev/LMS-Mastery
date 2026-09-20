<?php

namespace App\Http\Controllers;

use App\Enums\RoleEnum;
use App\Http\Requests\SendChatMessageRequest;
use App\Models\AiDocument;
use App\Models\ChatLog;
use App\Models\ChatMessage;
use App\Models\LearningMaterial;
use App\Models\StudentProgress;
use App\Services\ChatbotService;
use App\Services\PlatformSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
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
        $dbMaterials = $this->learningMaterialsForCitations($materialIds, $placement);

        $sources = collect($materialIds)
            ->map(function (string $rawCitation) use ($dbMaterials) {
                $cleanName = $this->citationFilename($rawCitation);
                $matched = $this->matchCitedMaterial($rawCitation, $dbMaterials);

                if ($matched) {
                    return [
                        'id' => (string) $matched->id,
                        'title' => $matched->original_name ?: $matched->name,
                        'url' => '/api/materials/'.$matched->id.'/download',
                    ];
                }

                return [
                    'id' => md5($rawCitation),
                    'title' => $cleanName !== '' ? $cleanName : $rawCitation,
                    'url' => '#',
                ];
            })
            ->unique(fn (array $source) => $source['url'] !== '#' ? $source['id'] : $source['title'])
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
                    $value = $item['material_id']
                        ?? $item['source_file']
                        ?? $item['id']
                        ?? $item['title']
                        ?? $item['name']
                        ?? null;

                    return is_scalar($value) && $value !== '' ? (string) $value : null;
                }

                return null;
            },
            $citations
        )));
    }

    /**
     * Last path segment of a chatbot citation ("Module 1 — Session 1 — file.pdf").
     */
    private function citationFilename(string $label): string
    {
        $trimmed = trim($label);

        foreach ([' — ', ' – ', ' - '] as $separator) {
            if (str_contains($trimmed, $separator)) {
                $parts = explode($separator, $trimmed);
                $trimmed = trim((string) array_pop($parts));
                break;
            }
        }

        return basename(str_replace('\\', '/', $trimmed));
    }

    private function normalizeFilename(string $value): string
    {
        $base = mb_strtolower($this->citationFilename($value));

        return preg_replace('/\s+/', '', $base) ?? $base;
    }

    /**
     * @param  list<string>  $citations
     * @param  array{diploma_id?: mixed, diploma_name?: mixed, group_id?: mixed}  $placement
     * @return \Illuminate\Support\Collection<int, LearningMaterial>
     */
    private function learningMaterialsForCitations(array $citations, array $placement)
    {
        if ($citations === []) {
            return collect();
        }

        $numericIds = array_values(array_filter($citations, static fn (string $value): bool => ctype_digit($value)));
        $filenames = [];

        foreach ($citations as $citation) {
            if (Str::isUuid($citation) || ctype_digit($citation)) {
                continue;
            }

            $filename = $this->citationFilename($citation);
            if ($filename !== '') {
                $filenames[] = $filename;
            }
        }

        $uuids = array_values(array_filter($citations, static fn (string $value): bool => Str::isUuid($value)));
        if ($uuids !== [] && Schema::hasTable('documents')) {
            $fromDocuments = AiDocument::query()
                ->whereIn('id', $uuids)
                ->pluck('source_file')
                ->filter()
                ->all();
            foreach ($fromDocuments as $sourceFile) {
                $filenames[] = $this->citationFilename((string) $sourceFile);
            }
        }

        $filenames = array_values(array_unique(array_filter($filenames)));
        if ($numericIds === [] && $filenames === []) {
            return collect();
        }

        $placementDiplomaId = $placement['diploma_id'] ?? null;
        $diplomaName = mb_strtolower((string) ($placement['diploma_name'] ?? ''));

        return LearningMaterial::query()
            ->whereIn('status', ['indexed', 'published', 'ready'])
            ->where(function ($query) use ($numericIds, $filenames): void {
                if ($numericIds !== []) {
                    $query->whereIn('id', $numericIds);
                }

                foreach ($filenames as $filename) {
                    $lower = mb_strtolower($filename);
                    $like = '%'.addcslashes($lower, '%_\\');
                    $query->orWhereRaw('LOWER(original_name) = ?', [$lower])
                        ->orWhereRaw('LOWER(name) = ?', [$lower])
                        ->orWhereRaw('LOWER(original_name) LIKE ?', [$like]);
                }
            })
            ->when($placementDiplomaId, function ($query) use ($placementDiplomaId, $diplomaName): void {
                $query->where(function ($scoped) use ($placementDiplomaId, $diplomaName): void {
                    $scoped->where('diploma_node_id', $placementDiplomaId)
                        ->orWhereNull('diploma_node_id');

                    if ($diplomaName !== '') {
                        $scoped->orWhereRaw('LOWER(diploma) = ?', [$diplomaName]);
                    }
                });
            })
            ->get();
    }

    /**
     * @param  \Illuminate\Support\Collection<int, LearningMaterial>  $materials
     */
    private function matchCitedMaterial(string $rawCitation, $materials): ?LearningMaterial
    {
        $needle = $this->normalizeFilename($rawCitation);

        $matched = $materials->first(function (LearningMaterial $material) use ($rawCitation, $needle): bool {
            if ((string) $material->id === $rawCitation) {
                return true;
            }

            foreach ([$material->original_name, $material->name] as $candidate) {
                $normalized = $this->normalizeFilename((string) $candidate);
                if ($normalized === '' || $needle === '') {
                    continue;
                }
                if ($normalized === $needle || str_ends_with($normalized, $needle) || str_ends_with($needle, $normalized)) {
                    return true;
                }
            }

            return false;
        });

        return $matched instanceof LearningMaterial ? $matched : null;
    }

}
