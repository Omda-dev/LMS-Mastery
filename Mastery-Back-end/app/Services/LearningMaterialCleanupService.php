<?php

namespace App\Services;

use App\Models\AcademicNode;
use App\Models\LearningMaterial;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

class LearningMaterialCleanupService
{
    /**
     * Hard-delete every learning material tied to this diploma, including
     * AI document rows. Storage files are removed after the surrounding
     * database transaction commits.
     */
    public function deleteMaterialsForDiploma(AcademicNode $diploma): void
    {
        $sessionIds = $this->sessionIdsForDiploma($diploma);

        $materials = LearningMaterial::query()
            ->where(function ($query) use ($diploma, $sessionIds) {
                $query->where('diploma_node_id', $diploma->id);

                if ($sessionIds !== []) {
                    $query->orWhereIn('session_node_id', $sessionIds);
                }
            })
            ->get();

        if ($materials->isEmpty()) {
            return;
        }

        $files = [];

        foreach ($materials as $material) {
            $this->purgeDocumentsForMaterial($material);
            $files[] = [
                'disk' => $material->disk ?: 'local',
                'path' => $material->path,
            ];
            $material->delete();
        }

        DB::afterCommit(function () use ($files) {
            foreach ($files as $file) {
                if (! $file['path']) {
                    continue;
                }

                try {
                    Storage::disk($file['disk'])->delete($file['path']);
                } catch (\Throwable $exception) {
                    Log::warning('[Materials] Could not delete stored file after diploma removal.', [
                        'disk' => $file['disk'],
                        'path' => $file['path'],
                        'error' => $exception->getMessage(),
                    ]);
                }
            }
        });
    }

    /**
     * @return list<string>
     */
    private function sessionIdsForDiploma(AcademicNode $diploma): array
    {
        $diploma->loadMissing(['children.children']);

        return $diploma->children
            ->where('level', 'session')
            ->pluck('id')
            ->concat(
                $diploma->children
                    ->where('level', 'course')
                    ->flatMap(fn (AcademicNode $course) => $course->children->where('level', 'session'))
                    ->pluck('id')
            )
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    private function purgeDocumentsForMaterial(LearningMaterial $material): void
    {
        $this->purgeAiDocuments($material->original_name);

        if ($material->name && $material->name !== $material->original_name) {
            $this->purgeAiDocuments($material->name);
        }
    }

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
        } catch (\Throwable $exception) {
            Log::warning('[Materials] Could not purge AI documents for '.$sourceFile.': '.$exception->getMessage());
        }
    }
}
