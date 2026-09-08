<?php

namespace App\Jobs;

use App\Models\LearningMaterial;
use App\Services\AI\AiIngestionService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Log;

class IngestAiDocuments implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public array $materialIds,
        public string $diplomaId,
        public array $relativePaths,
        public ?int $moduleId = null,
        public ?string $sessionId = null,
        public ?string $moduleName = null,
        public ?string $sessionName = null,
        public bool $forceReindex = false
    ) {
    }

    public function handle(AiIngestionService $aiIngestionService): void
    {
        $materials = LearningMaterial::whereIn('id', $this->materialIds)->get();
        if ($materials->isEmpty()) {
            return;
        }

        $files = [];
        foreach ($materials as $material) {
            $path = Storage::disk($material->disk)->path($material->path);
            if (file_exists($path)) {
                $files[] = [
                    'path' => $path,
                    'name' => $material->original_name
                ];
            }
        }

        if (empty($files)) {
            Log::warning('[IngestAiDocuments] No valid files found on disk for materials: ' . implode(',', $this->materialIds));
            foreach ($materials as $m) {
                $m->update(['status' => 'failed', 'processing_error' => 'File not found on disk.']);
            }
            return;
        }

        $ingestResult = $aiIngestionService->ingestFiles(
            diplomaId: $this->diplomaId,
            files: $files,
            relativePaths: $this->relativePaths,
            moduleId: $this->moduleId,
            sessionId: $this->sessionId,
            moduleName: $this->moduleName,
            sessionName: $this->sessionName,
            forceReindex: $this->forceReindex
        );

        if ($ingestResult['ok'] ?? false) {
            $data = $ingestResult['data'] ?? [];
            $skippedFiles = collect($data['skipped_files'] ?? []);
            $failedFiles = collect($data['failed_files'] ?? []);

            foreach ($materials as $m) {
                $isSkipped = $skippedFiles->contains(fn ($rel) => str_contains((string) $rel, $m->name) || str_contains((string) $rel, $m->original_name));
                $isFailed = $failedFiles->contains(fn ($rel) => str_contains((string) $rel, $m->name) || str_contains((string) $rel, $m->original_name));

                if ($isFailed) {
                    $m->update(['status' => 'failed', 'processing_error' => 'AI ingestion failed for this specific file.']);
                } elseif ($isSkipped) {
                    $m->update(['status' => 'skipped', 'processing_error' => 'File skipped by AI ingestion.']);
                } else {
                    $m->update(['status' => 'indexed', 'processing_error' => null]);
                }
            }
        } else {
            foreach ($materials as $m) {
                $m->update(['status' => 'failed', 'processing_error' => $ingestResult['message'] ?? 'Unknown AI ingestion error.']);
            }
        }
    }
}
