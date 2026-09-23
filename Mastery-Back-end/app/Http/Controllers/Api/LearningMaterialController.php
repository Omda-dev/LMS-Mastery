<?php

namespace App\Http\Controllers\Api;

use App\Enums\RoleEnum;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Material\BulkDeleteMaterialsRequest;
use App\Http\Requests\Api\Material\StoreLearningMaterialRequest;
use App\Http\Requests\Api\Material\UpdateLearningMaterialRequest;
use App\Http\Resources\LearningMaterialResource;
use App\Models\AcademicNode;
use App\Models\Group;
use App\Models\LearningMaterial;
use App\Models\Topic;
use App\Models\User;
use App\Services\AI\AiIngestionService;
use App\Services\Notifications\InAppNotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class LearningMaterialController extends Controller
{
    public function download(Request $request, LearningMaterial $material)
    {
        $isStudent = $request->user()->hasRole(RoleEnum::STUDENT->value);

        if ($isStudent) {
            abort_unless($this->isApprovedForStudents($material), 403);
            abort_unless($this->studentMayAccessMaterial($request, $material), 403);
        } else {
            abort_unless($request->user()->can('view', $material), 403);
        }

        abort_unless(
            Storage::disk($material->disk)->exists($material->path),
            404,
        );

        // ?inline=1 makes the browser display the file rather than download it.
        // The in-chat viewer uses it to open PDFs and images without routing them
        // through a blob.
        if ($request->boolean('inline')) {
            return Storage::disk($material->disk)->response(
                $material->path,
                $material->original_name,
                ['Content-Type' => $this->inlineMimeType($material)],
            );
        }

        return Storage::disk($material->disk)->download(
            $material->path,
            $material->original_name,
        );
    }

    /**
     * Older material is stored with a .bin path, so letting Laravel guess the
     * type from it yields application/octet-stream — and Chrome then downloads
     * the file instead of showing it, leaving the iframe blank and the request
     * reported as 204. The type recorded at upload is more accurate, with the
     * original filename's extension behind it as a fallback.
     */
    private function inlineMimeType(LearningMaterial $material): string
    {
        $mime = (string) $material->mime_type;

        if ($mime !== '' && $mime !== 'application/octet-stream') {
            return $mime;
        }

        $extension = strtolower(
            pathinfo((string) $material->original_name, PATHINFO_EXTENSION)
        );

        return match ($extension) {
            'pdf' => 'application/pdf',
            'png' => 'image/png',
            'jpg', 'jpeg' => 'image/jpeg',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'svg' => 'image/svg+xml',
            default => $mime !== '' ? $mime : 'application/octet-stream',
        };
    }

    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', LearningMaterial::class);

        $perPage = max(1, min((int) $request->integer('per_page', 50), 100));

        $materials = LearningMaterial::query()
            ->with([
                'uploader',
                'reviewer',
                'deletionRequester',
                'diplomaNode',
                'sessionNode',
                'topic',
                'group',
            ])
            ->when(
                $request->user()->hasRole(RoleEnum::INSTRUCTOR->value),
                fn($query) => $query->where(
                    'uploaded_by',
                    $request->user()->id,
                ),
            )
            ->latest()
            ->paginate($perPage);

        return $this->success(
            LearningMaterialResource::collection($materials),
            'Learning materials retrieved successfully',
        );
    }

    public function store(
        StoreLearningMaterialRequest $request
    ): JsonResponse {
        @set_time_limit(600);
        $validated = $request->validated();
        $files = $request->file('files') ?: ($request->file('file') ? [$request->file('file')] : []);
        $relativePaths = $request->input('relative_paths') ?: [];

        if (empty($files)) {
            return $this->error('No valid file uploaded.', 422);
        }

        $folderSessions = $this->mapFolderFilesToCourseSessions($request, $validated, $files);
        if ($folderSessions) {
            $validated['session_node_id'] = $folderSessions->first()->id;
        }

        [$diploma, $session] = $this->academicContext($validated);

        // A scoped instructor can only upload against their assigned diploma.
        // An instructor with no diploma assignment cannot upload at all.
        if ($request->user()->hasRole(RoleEnum::INSTRUCTOR->value)
            && ! $request->user()->hasRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value)
        ) {
            $scopeDiplomaIds = $request->user()->academicScopeAssignments()
                ->pluck('diploma_node_id')
                ->map(fn ($id) => (string) $id)
                ->filter()
                ->unique();
            abort_if(
                $scopeDiplomaIds->isEmpty(),
                403,
                'You must be assigned to a diploma before uploading material.',
            );
            abort_unless(
                $scopeDiplomaIds->contains((string) $diploma->id),
                403,
                'You can only upload material to your assigned diploma.',
            );
        }

        // Target cohorts: none (diploma-wide) or one or more groups — the file
        // is stored once per group so it appears only in the selected groups.
        $groupInput = $validated['group_ids']
            ?? (isset($validated['group_id']) ? [$validated['group_id']] : []);
        $groups = $this->resolveUploadGroups(array_values(array_unique(array_filter($groupInput))), $diploma);
        abort_if(
            $groups->isEmpty() && empty($validated['topic_id']),
            422,
            Group::UPLOAD_REQUIRES_ACTIVE_MESSAGE,
        );
        $targetGroups = $groups->isNotEmpty() ? $groups->all() : [null];

        // Optional course scoping — the academic "Diploma → Course → Session"
        // upload. When a course is chosen we trust the picked session as-is and
        // map the course to the AI "module" so files land under the right
        // Module/Session instead of the default Module 1.
        [$course] = $this->courseContext(
            $validated['course_node_id'] ?? null,
            $diploma,
            $session,
        );

        $topicId = $this->resolvedTopicId($validated['topic_id'] ?? null, $diploma);

        $uploadNames = array_map(
            static fn ($file) => $file->getClientOriginalName(),
            $files,
        );

        if ($this->hasDuplicateUploadNames($uploadNames) || $this->materialNamesAlreadyStored($uploadNames)) {
            return $this->error('already exists', 422);
        }

        $disk = 'local';
        $createdMaterials = [];

        foreach ($files as $idx => $file) {
            $originalName = $file->getClientOriginalName();
            $relPath = $relativePaths[$idx] ?? $originalName;
            $extension = $file->getClientOriginalExtension()
                ?: pathinfo($originalName, PATHINFO_EXTENSION);
            $contents = file_get_contents($file->getRealPath());
            $mimeType = $file->getMimeType();
            $sizeBytes = $file->getSize();

            $targetSession = $folderSessions
                ? $folderSessions->values()->get($idx)
                : ($course
                    ? $session
                    : $this->resolveSessionNodeForFile($diploma->id, (string) $relPath, $originalName, $session));

            abort_unless($targetSession, 422, 'Unable to match this file to a session.');

            // One row per target group; each row gets its own stored copy so
            // deleting one material never removes another's file.
            foreach ($targetGroups as $targetGroup) {
                $storedPath = 'learning-materials/'.Str::uuid()->toString()
                    .($extension !== '' ? '.'.$extension : '');
                Storage::disk($disk)->put($storedPath, $contents);

                $material = LearningMaterial::create([
                    'uploaded_by' => $request->user()->id,
                    'name' => $originalName,
                    'original_name' => $originalName,
                    'disk' => $disk,
                    'path' => $storedPath,
                    'mime_type' => $mimeType,
                    'size_bytes' => $sizeBytes,

                    'diploma_node_id' => $diploma->id,
                    'session_node_id' => $targetSession->id,
                    'topic_id' => $topicId,
                    'group_id' => $targetGroup?->id,

                    'diploma' => $diploma->title,
                    'session' => $targetSession->title,
                    'status' => 'processing',
                    'reviewed_by' => null,
                    'reviewed_at' => null,
                ]);

                $createdMaterials[] = $material;
            }
        }

        $autoPublish = $this->publishesMaterialsWithoutReview($request->user());

        if ($autoPublish) {
            @set_time_limit(630);
            foreach ($createdMaterials as $material) {
                $this->publishMaterialWithoutReview($material, $request->user());
            }
        } else {
            app(InAppNotificationService::class)->sendToRoles(
                [RoleEnum::ACADEMIC_ADMINISTRATOR->value],
                'approval',
                'Material needs review',
                "{$createdMaterials[0]->name} was uploaded by {$request->user()->name} and is awaiting review.",
                'academic-materials',
                ['materialId' => $createdMaterials[0]->id],
                $request->user()->id,
            );
        }

        $ids = collect($createdMaterials)->pluck('id');
        $freshMaterials = LearningMaterial::query()
            ->whereIn('id', $ids)
            ->with([
                'uploader',
                'reviewer',
                'deletionRequester',
                'diplomaNode',
                'sessionNode',
                'topic',
                'group',
            ])
            ->get();

        $payload = (! $request->hasFile('files') && $freshMaterials->count() === 1)
            ? LearningMaterialResource::make($freshMaterials->first())
            : LearningMaterialResource::collection($freshMaterials);

        return $this->success(
            $payload,
            $autoPublish
                ? 'Learning material uploaded successfully'
                : 'Learning material uploaded and awaiting approval',
            201
        );
    }

    public function update(
        UpdateLearningMaterialRequest $request,
        LearningMaterial $material
    ): JsonResponse {
        Gate::authorize('update', $material);

        $validated = $request->validated();

        [$diploma, $session, $group] = $this->academicContext(
            $validated,
            $material,
        );

        if (! empty($validated['course_node_id'])) {
            $this->courseContext($validated['course_node_id'], $diploma, $session);
        }

        $attributes = [
            'name' => $material->name,
            'diploma_node_id' => $diploma->id,
            'session_node_id' => $session->id,
            'group_id' => $group?->id ?? $material->group_id,
            'diploma' => $diploma->title,
            'session' => $session->title,
        ];

        $replacement = $request->file('file');

        if ($replacement) {
            @set_time_limit(600);

            $oldDisk = $material->disk;
            $oldPath = $material->path;
            $oldSourceFile = $material->original_name;

            $originalName = $replacement->getClientOriginalName();
            $attributes['name'] = $originalName;
            $attributes['original_name'] = $originalName;
            $attributes['mime_type'] = $replacement->getMimeType();
            $attributes['size_bytes'] = $replacement->getSize();
            $attributes['processing_error'] = null;

            // Content changed: previous approval no longer holds, and the file
            // must not stay in the AI index until it is approved again.
            $attributes['reviewed_by'] = null;
            $attributes['reviewed_at'] = null;
            $attributes['status'] = 'processing';
            $attributes['processing_error'] = null;

            $this->purgeAiDocuments($oldSourceFile);

            $attributes['path'] = $replacement->store('learning-materials', $material->disk ?: 'local');

            $material->update($attributes);

            Storage::disk($oldDisk)->delete($oldPath);

            if ($this->publishesMaterialsWithoutReview($request->user())) {
                $this->publishMaterialWithoutReview($material, $request->user());
            }
        } else {
            $material->update($attributes);
        }

        return $this->success(
            LearningMaterialResource::make(
                $material->fresh()->load([
                    'uploader',
                    'reviewer',
                    'deletionRequester',
                    'diplomaNode',
                    'sessionNode',
                    'group',
                ]),
            ),
            'Learning material updated successfully',
        );
    }

    /**
     * The module and session a file is indexed under in the chatbot.
     *
     * The AI service stores session_id as "{module}_{index}", and needs the index
     * on its own to build the "Module X / Session Y" path for a single file.
     * When a file is not indexed, the session number is inferred from its title
     * (for example "Session 2" -> 2) and the module taken from any other file in
     * the same session.
     *
     * @return array{module_id: int|null, session_index: string|null}
     */
    private function aiDocumentLocation(?string $sourceFile, ?string $sessionTitle): array
    {
        $empty = ['module_id' => null, 'session_index' => null];

        try {
            $row = $sourceFile
                ? DB::table('documents')
                    ->select('module_id', 'session_id')
                    ->where(function ($query) use ($sourceFile) {
                        $query->where('source_file', $sourceFile)
                            ->orWhere('source_file', 'like', '%'.$sourceFile);
                    })
                    ->whereNotNull('module_id')
                    ->first()
                : null;

            if (! $row && $sessionTitle && preg_match('/(\d+)/', $sessionTitle, $matches)) {
                // Not indexed before — attach it to the same module as the rest
                // of the session's files.
                $index = $matches[1];
                $row = DB::table('documents')
                    ->select('module_id', 'session_id')
                    ->whereNotNull('module_id')
                    ->where('session_id', 'like', '%_'.$index)
                    ->first();
            }

            if (! $row) {
                return $empty;
            }

            $sessionId = (string) ($row->session_id ?? '');
            $index = str_contains($sessionId, '_') ? substr($sessionId, strrpos($sessionId, '_') + 1) : $sessionId;

            return [
                'module_id' => $row->module_id !== null ? (int) $row->module_id : null,
                'session_index' => $index !== '' ? $index : null,
            ];
        } catch (\Throwable $e) {
            Log::warning('[Materials] Could not resolve AI document location: '.$e->getMessage());

            return $empty;
        }
    }

    /**
     * Deletes a file's chunks from the documents table the chatbot reads from.
     * That table is written by the AI service and lives in the same database.
     */
    private function purgeAiDocuments(?string $sourceFile): void
    {
        if (! $sourceFile || ! Schema::hasTable('documents')) {
            return;
        }

        $escaped = addcslashes($sourceFile, '%_\\');

        try {
            DB::table('documents')
                ->where(function ($query) use ($sourceFile, $escaped): void {
                    $query->where('source_file', $sourceFile)
                        ->orWhere('source_file', 'like', '%'.$escaped);
                })
                ->delete();
        } catch (\Throwable $e) {
            Log::warning("[Materials] Could not purge AI documents for {$sourceFile}: ".$e->getMessage());
        }
    }

    private function purgeDocumentsForMaterial(LearningMaterial $material): void
    {
        $this->purgeAiDocuments($material->original_name);

        if ($material->name && $material->name !== $material->original_name) {
            $this->purgeAiDocuments($material->name);
        }
    }

    public function requestDeletion(
        Request $request,
        LearningMaterial $material
    ): JsonResponse {
        Gate::authorize(
            'requestDeletion',
            $material,
        );

        if ($material->deletion_requested_at) {
            return $this->error(
                'A deletion request is already pending for this material.',
                409,
            );
        }

        $material->update([
            'deletion_requested_at' => now(),
            'deletion_requested_by' => $request->user()->id,
        ]);

        return $this->success(
            LearningMaterialResource::make(
                $material->fresh()->load([
                    'uploader',
                    'deletionRequester',
                ]),
            ),
            'Deletion request submitted for administrator approval',
        );
    }

    public function reviewDeletion(
        Request $request,
        LearningMaterial $material
    ): JsonResponse {
        Gate::authorize(
            'reviewDeletion',
            $material,
        );

        $validated = $request->validate([
            'decision' => [
                'required',
                Rule::in(['approve', 'reject']),
            ],
        ]);

        if (! $material->deletion_requested_at) {
            return $this->error(
                'This material has no pending deletion request.',
                409,
            );
        }

        if ($validated['decision'] === 'reject') {
            $requester = $material->deletionRequester;

            $material->update([
                'deletion_requested_at' => null,
                'deletion_requested_by' => null,
            ]);

            if ($requester) {
                app(InAppNotificationService::class)->send(
                    $requester,
                    'announcement',
                    'Material deletion request rejected',
                    "The deletion request for {$material->name} was rejected.",
                    'instructor-materials',
                    ['materialId' => $material->id],
                );
            }

            return $this->success(
                LearningMaterialResource::make(
                    $material->fresh()->load([
                        'uploader',
                        'deletionRequester',
                    ]),
                ),
                'Deletion request rejected',
            );
        }

        $requester = $material->deletionRequester;

        try {
            $deleted = DB::transaction(function () use ($material) {
                $locked = LearningMaterial::query()
                    ->whereKey($material->id)
                    ->lockForUpdate()
                    ->first();

                abort_unless($locked, 404);

                $locked->loadMissing('uploader');
                $this->purgeDocumentsForMaterial($locked);

                if (! $locked->delete()) {
                    throw new \RuntimeException('Learning material could not be deleted.');
                }

                return $locked;
            });
        } catch (\RuntimeException|\Illuminate\Database\QueryException $exception) {
            Log::error('[Materials] Database delete failed.', [
                'material_id' => $material->id,
                'error' => $exception->getMessage(),
            ]);

            return $this->error('Learning material could not be deleted.', 500);
        }

        if ($requester) {
            app(InAppNotificationService::class)->send(
                $requester,
                'announcement',
                'Material deleted',
                "{$deleted->name} was deleted after approval.",
                'instructor-materials',
            );
        }

        $this->finalizeMaterialDeletion($deleted, (int) $request->user()->id);

        return $this->success(
            ['id' => $deleted->id],
            'Learning material deleted successfully',
        );
    }

    public function updateProcessingStatus(
        Request $request,
        LearningMaterial $material
    ): JsonResponse {
        Gate::authorize(
            'approve',
            $material,
        );

        $validated = $request->validate([
            'status' => [
                'required',
                Rule::in([
                    'processing',
                    'indexed',
                    'failed',
                ]),
            ],
            'error' => [
                'nullable',
                'string',
                'max:2000',
                Rule::requiredIf(
                    $request->input('status') === 'failed'
                ),
            ],
        ]);

        $reviewed = in_array($validated['status'], ['indexed', 'failed'], true);

        if ($validated['status'] === 'indexed') {
            @set_time_limit(630);
            $ingestResult = $this->ingestStoredMaterial($material);
            $ingestMessage = strtolower((string) ($ingestResult['message'] ?? ''));
            $timedOut = ! ($ingestResult['ok'] ?? false)
                && (str_contains($ingestMessage, 'timeout') || str_contains($ingestMessage, 'timed out'));

            if ($timedOut) {
                return $this->error(
                    'Indexing this material took longer than 10 minutes. Please try again.',
                    504,
                );
            }
        }

        $material->update([
            'status' => $validated['status'],
            'processing_error' =>
            $validated['status'] === 'failed'
                ? $validated['error']
                : null,
            'reviewed_by' => $reviewed ? $request->user()->id : null,
            'reviewed_at' => $reviewed ? now() : null,
        ]);

        $material->loadMissing(['uploader', 'diplomaNode', 'sessionNode.parent']);

        if ($validated['status'] === 'failed') {
            $this->purgeAiDocuments($material->original_name);
        }

        if (
            $material->uploader
            && $material->uploaded_by !== $request->user()->id
        ) {
            $failed = $validated['status'] === 'failed';
            $approved = $validated['status'] === 'indexed';

            app(InAppNotificationService::class)->send(
                $material->uploader,
                $failed ? 'announcement' : 'approval',
                $failed
                    ? 'Material rejected'
                    : ($approved ? 'Material approved' : 'Material processing updated'),
                $failed
                    ? "{$material->name} was rejected. {$validated['error']}"
                    : ($approved
                        ? "{$material->name} was approved and is now available to students."
                        : "{$material->name} is now {$validated['status']}."),
                'instructor-materials',
                ['materialId' => $material->id],
            );
        }

        return $this->success(
            LearningMaterialResource::make(
                $material->fresh()->load([
                    'uploader',
                    'reviewer',
                    'deletionRequester',
                    'diplomaNode',
                    'sessionNode',
                    'group',
                ]),
            ),
            'Material processing status updated successfully',
        );
    }

    public function destroy(
        Request $request,
        LearningMaterial $material
    ): JsonResponse {
        Gate::authorize('delete', $material);

        $material->loadMissing('uploader');

        try {
            $deleted = DB::transaction(function () use ($material) {
                $locked = LearningMaterial::query()
                    ->whereKey($material->id)
                    ->lockForUpdate()
                    ->first();

                abort_unless($locked, 404);

                $locked->loadMissing('uploader');
                $this->purgeDocumentsForMaterial($locked);

                if (! $locked->delete()) {
                    throw new \RuntimeException('Learning material could not be deleted.');
                }

                return $locked;
            });
        } catch (\RuntimeException|\Illuminate\Database\QueryException $exception) {
            Log::error('[Materials] Database delete failed.', [
                'material_id' => $material->id,
                'error' => $exception->getMessage(),
            ]);

            return $this->error('Learning material could not be deleted.', 500);
        }

        $this->finalizeMaterialDeletion($deleted, (int) $request->user()->id);

        return $this->success(
            ['id' => $deleted->id],
            'Learning material deleted successfully',
        );
    }

    /**
     * POST /api/materials/bulk-delete
     *
     * Bulk counterpart to destroy() above — same effective permission
     * (LearningMaterialPolicy::canModerate(), via the new class-level
     * deleteAny() ability, since delete() itself never varies per material),
     * same hard-delete + storage-cleanup + uploader-notification behavior
     * per material. destroy() itself is intentionally left untouched.
     *
     * All-or-nothing: every requested id must exist (also guaranteed by
     * BulkDeleteMaterialsRequest's `exists:learning_materials,id` rule, but
     * re-checked here under a row lock in case a row vanished between
     * validation and this request — mirrors QuestionController::bulkRetire()'s
     * exact pattern). Any missing id aborts the whole request with 422 and
     * deletes nothing. File cleanup and notifications only happen after the
     * DB transaction has committed, so a rolled-back delete never orphans a
     * file or sends a stale notification.
     */
    public function bulkDestroy(BulkDeleteMaterialsRequest $request): JsonResponse
    {
        Gate::authorize('deleteAny', LearningMaterial::class);

        $ids = $request->validated('material_ids');

        $materials = DB::transaction(function () use ($ids) {
            $materials = LearningMaterial::query()
                ->whereIn('id', $ids)
                ->lockForUpdate()
                ->get();

            abort_if(
                $materials->count() !== count($ids),
                422,
                'One or more materials could not be found.',
            );

            $materials->load('uploader');

            foreach ($materials as $material) {
                $this->purgeDocumentsForMaterial($material);
                $material->delete();
            }

            return $materials;
        });

        $actingUserId = (int) $request->user()->id;
        foreach ($materials as $material) {
            $this->finalizeMaterialDeletion($material, $actingUserId);
        }

        return $this->success(
            [
                'deleted_ids' => $materials->pluck('id')->values()->all(),
                'count' => $materials->count(),
            ],
            'Learning materials deleted successfully',
        );
    }

    /**
     * Shared only by bulkDestroy() above — destroy() keeps its own,
     * unmodified inline logic (extracting a helper there risked changing its
     * ordering; not worth it for one call site). Replicates destroy()'s
     * exact uploader-notification copy/condition and storage cleanup call
     * for one already-deleted material.
     */
    private function finalizeMaterialDeletion(LearningMaterial $material, int $actingUserId): void
    {
        $uploader = $material->uploader;

        if ($uploader && (int) $material->uploaded_by !== $actingUserId) {
            app(InAppNotificationService::class)->send(
                $uploader,
                'announcement',
                'Material deleted',
                "{$material->name} was deleted after review.",
                'instructor-materials',
            );
        }

        Storage::disk($material->disk)->delete($material->path);
    }

    private function isApprovedForStudents(LearningMaterial $material): bool
    {
        return in_array(strtolower((string) $material->status), ['indexed', 'published'], true);
    }

    private function studentMayAccessMaterial(Request $request, LearningMaterial $material): bool
    {
        $student = $request->user()?->resolveStudentProfile();
        if (! $student?->hasChatPlacement()) {
            return false;
        }

        $placement = $student->chatPlacement();
        $diplomaId = (string) ($placement['diploma_id'] ?? '');

        if ($diplomaId === '') {
            return false;
        }

        if ((string) $material->diploma_node_id === $diplomaId) {
            return true;
        }

        return $material->diploma_node_id === null;
    }

    /**
     * @param  list<string>  $originalNames
     */
    private function hasDuplicateUploadNames(array $originalNames): bool
    {
        $keys = array_map(
            static fn (string $name): string => mb_strtolower(trim($name)),
            $originalNames,
        );

        return count($keys) !== count(array_unique($keys));
    }

    /**
     * @param  list<string>  $originalNames
     */
    private function materialNamesAlreadyStored(array $originalNames): bool
    {
        $keys = array_values(array_unique(array_filter(array_map(
            static fn (string $name): string => mb_strtolower(trim($name)),
            $originalNames,
        ))));

        if ($keys === []) {
            return false;
        }

        $placeholders = implode(',', array_fill(0, count($keys), '?'));

        return LearningMaterial::query()
            ->where(function ($query) use ($placeholders, $keys): void {
                $query->whereRaw("LOWER(original_name) IN ({$placeholders})", $keys)
                    ->orWhereRaw("LOWER(name) IN ({$placeholders})", $keys);
            })
            ->exists();
    }

    private function publishesMaterialsWithoutReview(?User $user): bool
    {
        return (bool) $user?->hasRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value);
    }

    /**
     * Academic uploads skip the approval queue: mark reviewed and index immediately.
     * Ingestion is attempted the same way as the Approve action; a timeout is the
     * only failure that keeps the file out of the student/assistant pool.
     */
    private function publishMaterialWithoutReview(LearningMaterial $material, User $actor): void
    {
        $ingestResult = $this->ingestStoredMaterial($material);
        $message = strtolower((string) ($ingestResult['message'] ?? ''));
        $timedOut = ! ($ingestResult['ok'] ?? false)
            && (str_contains($message, 'timeout') || str_contains($message, 'timed out'));

        $material->update([
            'status' => $timedOut ? 'failed' : 'indexed',
            'processing_error' => $timedOut ? (string) ($ingestResult['message'] ?? 'Indexing timed out.') : null,
            'reviewed_by' => $actor->id,
            'reviewed_at' => now(),
        ]);
    }

    /**
     * Send an already-stored, already-approved file to the chatbot index.
     */
    private function ingestStoredMaterial(LearningMaterial $material): array
    {
        $fullPath = Storage::disk($material->disk)->path($material->path);
        if (! is_file($fullPath)) {
            return ['ok' => false, 'message' => 'Stored file is missing.'];
        }

        $material->loadMissing(['diplomaNode', 'sessionNode.parent']);
        $diploma = $material->diplomaNode;
        $session = $material->sessionNode;
        $course = $session?->parent?->level === 'course' ? $session->parent : null;

        $moduleId = null;
        $sessionIndex = null;
        if ($course && $diploma) {
            [, $moduleId, $sessionIndex] = $this->courseContext($course->id, $diploma, $session);
        }

        $file = new \Illuminate\Http\UploadedFile(
            $fullPath,
            $material->original_name,
            $material->mime_type,
            null,
            true
        );

        $diplomaId = strtolower(str_replace(' ', '_', $material->diploma ?? $diploma?->title ?? 'ai_mastery'));

        return app(AiIngestionService::class)->ingestFiles(
            diplomaId: $diplomaId,
            files: [$file],
            relativePaths: [$material->original_name],
            moduleId: $moduleId,
            sessionId: $sessionIndex !== null ? (string) $sessionIndex : null,
            moduleName: $course?->title ?? $material->diploma ?? $diploma?->title,
            sessionName: $material->session ?? $session?->title,
            forceReindex: true,
        );
    }

    /**
     * Taxonomy uploads tag a leaf topic; other uploads may omit it.
     */
    private function resolvedTopicId(?string $topicId, AcademicNode $diploma): ?string
    {
        if (! $topicId) {
            return null;
        }

        $topic = Topic::query()
            ->leafTopics()
            ->where('id', $topicId)
            ->where('diploma_node_id', $diploma->id)
            ->where('status', '!=', Topic::STATUS_RETIRED)
            ->whereHas('parentTopic', function ($parent) {
                $parent->where('kind', Topic::KIND_GROUP)
                    ->where('status', '!=', Topic::STATUS_RETIRED);
            })
            ->first();

        abort_unless($topic, 422, 'Choose an existing topic in this diploma.');

        return $topic->id;
    }

    /**
     * Resolve and validate the academic context.
     *
     * For create requests all IDs come from the request.
     * For update requests omitted IDs fall back to the existing material.
     */
    private function academicContext(
        array $validated,
        ?LearningMaterial $material = null
    ): array {
        $diplomaNodeId = $validated['diploma_node_id'] ?? $material?->diploma_node_id;
        $sessionNodeId = $validated['session_node_id'] ?? $material?->session_node_id;
        $groupId = $validated['group_id'] ?? $material?->group_id;

        abort_unless($diplomaNodeId, 422, 'A diploma node is required.');

        if (! $sessionNodeId && $diplomaNodeId) {
            $sessionNodeId = AcademicNode::query()
                ->where('parent_id', $diplomaNodeId)
                ->where('level', 'session')
                ->first()?->id;

            if (! $sessionNodeId) {
                $moduleIds = AcademicNode::query()
                    ->where('parent_id', $diplomaNodeId)
                    ->whereIn('level', ['module', 'course'])
                    ->pluck('id');

                if ($moduleIds->isNotEmpty()) {
                    $sessionNodeId = AcademicNode::query()
                        ->whereIn('parent_id', $moduleIds)
                        ->where('level', 'session')
                        ->first()?->id;
                }
            }

            if (! $sessionNodeId) {
                $defaultSession = AcademicNode::query()->create([
                    'parent_id' => $diplomaNodeId,
                    'level' => 'session',
                    'title' => 'Session 1',
                    'status' => 'active',
                ]);
                $sessionNodeId = $defaultSession->id;
            }
        }

        abort_unless($sessionNodeId, 422, 'A session node is required.');

        $diploma = AcademicNode::query()->findOrFail($diplomaNodeId);
        $session = AcademicNode::query()->with('parent')->findOrFail($sessionNodeId);

        abort_unless(
            $diploma->level === 'diploma',
            422,
            'The selected diploma node is invalid.'
        );

        abort_unless(
            $session->level === 'session',
            422,
            'The selected session node is invalid.'
        );

        $sessionBelongs =
            (string) $session->parent_id === (string) $diploma->id
            || (string) $session->parent?->parent_id === (string) $diploma->id;

        abort_unless(
            $sessionBelongs,
            422,
            'The selected session does not belong to the selected diploma.'
        );

        $group = null;

        if ($groupId) {
            $group = Group::query()->findOrFail($groupId);

            abort_unless(
                (string) $group->academic_node_id === (string) $diploma->id,
                422,
                'The selected group does not belong to the selected diploma.',
            );
        }

        return [$diploma, $session, $group];
    }

    /**
     * Validate the selected upload groups and confirm they belong to the diploma.
     *
     * @param  list<string>  $groupIds
     * @return \Illuminate\Support\Collection<int, Group>
     */
    private function resolveUploadGroups(array $groupIds, AcademicNode $diploma): \Illuminate\Support\Collection
    {
        if (empty($groupIds)) {
            return collect();
        }

        $groups = Group::query()->whereIn('id', $groupIds)->get();

        abort_unless(
            $groups->count() === count($groupIds),
            422,
            'One or more selected groups do not exist.',
        );
        abort_unless(
            $groups->every(fn (Group $group) => (string) $group->academic_node_id === (string) $diploma->id),
            422,
            'Every selected group must belong to the selected diploma.',
        );
        abort_if(
            $groups->contains(fn (Group $group) => $group->isEnded()),
            422,
            Group::ENDED_GROUP_UPLOAD_MESSAGE,
        );
        abort_unless(
            $groups->every(fn (Group $group) => $group->isActive()),
            422,
            Group::UPLOAD_REQUIRES_ACTIVE_MESSAGE,
        );

        return $groups;
    }

    /**
     * Resolve an optional course scope for an upload.
     *
     * Returns [course, moduleId, sessionIndex] where moduleId is the course's
     * 1-based position among the diploma's courses (the AI "module") and
     * sessionIndex is the session's 1-based position inside that course.
     * Returns [null, null, null] when no course was chosen.
     *
     * @return array{0: AcademicNode|null, 1: int|null, 2: int|null}
     */
    private function courseContext(
        ?string $courseNodeId,
        AcademicNode $diploma,
        AcademicNode $session,
    ): array {
        if (! $courseNodeId) {
            return [null, null, null];
        }

        $course = AcademicNode::query()
            ->where('id', $courseNodeId)
            ->where('level', 'course')
            ->where('parent_id', $diploma->id)
            ->first();

        abort_unless($course, 422, 'The selected course does not belong to the selected diploma.');

        abort_unless(
            (string) $session->parent_id === (string) $course->id,
            422,
            'The selected session does not belong to the selected course.',
        );

        $courseIds = AcademicNode::query()
            ->where('parent_id', $diploma->id)
            ->where('level', 'course')
            ->orderBy('created_at')
            ->pluck('id')
            ->map(fn ($id) => (string) $id)
            ->all();
        $modulePos = array_search((string) $course->id, $courseIds, true);
        $moduleId = $modulePos === false ? 1 : $modulePos + 1;

        $sessionIds = AcademicNode::query()
            ->where('parent_id', $course->id)
            ->where('level', 'session')
            ->orderBy('created_at')
            ->pluck('id')
            ->map(fn ($id) => (string) $id)
            ->all();
        $sessionPos = array_search((string) $session->id, $sessionIds, true);
        $sessionIndex = $sessionPos === false ? 1 : $sessionPos + 1;

        return [$course, $moduleId, $sessionIndex];
    }

    /**
     * Folder uploads must send one supported file per session in the selected
     * course, in order (file 1 → session 1, file 2 → session 2).
     *
     * @param  array<int, \Illuminate\Http\UploadedFile>  $files
     * @return \Illuminate\Support\Collection<int, AcademicNode>|null
     */
    private function mapFolderFilesToCourseSessions(
        Request $request,
        array $validated,
        array $files,
    ): ?\Illuminate\Support\Collection {
        if (! $request->hasFile('files')) {
            return null;
        }

        $courseId = $validated['course_node_id'] ?? null;
        abort_unless($courseId, 422, 'Choose a course. Folder files must match that course\'s sessions one-to-one.');

        $diplomaId = $validated['diploma_node_id'] ?? null;
        $course = AcademicNode::query()
            ->where('id', $courseId)
            ->where('level', 'course')
            ->when($diplomaId, fn ($query) => $query->where('parent_id', $diplomaId))
            ->first();

        abort_unless($course, 422, 'The selected course does not belong to the selected diploma.');

        $sessions = AcademicNode::query()
            ->where('parent_id', $course->id)
            ->where('level', 'session')
            ->orderBy('created_at')
            ->orderBy('title')
            ->get()
            ->keyBy(fn (AcademicNode $session) => (string) $session->id);

        abort_if(
            $sessions->isEmpty(),
            422,
            'This course has no sessions. Add sessions in Academic Structure first.',
        );

        $fileCount = count($files);
        $sessionCount = $sessions->count();
        abort_unless(
            $fileCount === $sessionCount,
            422,
            "The number of files must equal the number of sessions in this course. This course has {$sessionCount} sessions, but the folder has {$fileCount} supported files.",
        );

        $requested = array_values(array_filter((array) $request->input('session_node_ids', [])));
        if ($requested !== []) {
            abort_unless(
                count($requested) === $sessionCount,
                422,
                'The number of files must equal the number of sessions in this course.',
            );

            $uniqueRequested = array_values(array_unique(array_map('strval', $requested)));
            abort_unless(
                count($uniqueRequested) === $sessionCount,
                422,
                'Each file must map to a different session in this course.',
            );

            $ordered = collect();
            foreach ($requested as $sessionId) {
                $session = $sessions->get((string) $sessionId);
                abort_unless($session, 422, 'Each file must map to a session in the selected course.');
                $ordered->push($session);
            }

            return $ordered->values();
        }

        return $sessions->values();
    }

    private function resolveSessionNodeForFile(
        string $diplomaNodeId,
        string $relativePath,
        string $originalName,
        AcademicNode $defaultSession
    ): AcademicNode {
        $targetStr = $relativePath . ' ' . $originalName;

        if (preg_match('/session[\s_\-]*(\d+)/i', $targetStr, $matches)) {
            $num = $matches[1];
            $expectedTitle = "Session {$num}";

            // Sessions may sit directly under the diploma, or nested under a
            // course/module of that diploma.
            $parentIds = AcademicNode::query()
                ->where('parent_id', $diplomaNodeId)
                ->whereIn('level', ['course', 'module'])
                ->pluck('id')
                ->push($diplomaNodeId)
                ->all();

            $found = AcademicNode::query()
                ->whereIn('parent_id', $parentIds)
                ->where('level', 'session')
                ->where(function ($q) use ($expectedTitle, $num) {
                    $q->where('title', 'ILIKE', $expectedTitle)
                      ->orWhere('title', 'ILIKE', "Session %{$num}%");
                })
                ->first();

            if ($found) {
                return $found;
            }

            return $defaultSession;
        }

        return $defaultSession;
    }
}
