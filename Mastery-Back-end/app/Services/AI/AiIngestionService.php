<?php

namespace App\Services\AI;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class AiIngestionService
{
    private string $baseUrl;

    public function __construct()
    {
        $this->baseUrl = config('chatbot.base_url', 'http://127.0.0.1:8001');
    }

    /**
     * Send file(s) and relative paths to Python Chatbot AI Service for ingestion.
     *
     * Returns an array detailing skipped, failed, and indexed files.
     */
    public function ingestFiles(
        string $diplomaId,
        array $files,
        array $relativePaths,
        ?int $moduleId = null,
        ?string $sessionId = null,
        ?string $moduleName = null,
        ?string $sessionName = null,
        bool $forceReindex = false
    ): array {
        if (! config('chatbot.enabled', true) || empty($files)) {
            return ['ok' => false, 'message' => 'Chatbot ingestion disabled or empty files.'];
        }

        try {
            $request = Http::timeout(300)->connectTimeout(15);

            // Attach all files to HTTP multipart request
            foreach ($files as $file) {
                if ($file instanceof UploadedFile) {
                    $request = $request->attach(
                        'files',
                        file_get_contents($file->getRealPath()),
                        $file->getClientOriginalName()
                    );
                } elseif (is_array($file) && isset($file['path']) && isset($file['name'])) {
                    $request = $request->attach(
                        'files',
                        file_get_contents($file['path']),
                        $file['name']
                    );
                }
            }

            // Attach relative paths
            foreach ($relativePaths as $relPath) {
                $request = $request->attach('relative_paths', (string) $relPath);
            }

            $fields = [
                'diploma_id' => (string) $diplomaId,
                'force_reindex' => $forceReindex ? 'true' : 'false',
            ];

            if ($moduleId !== null) {
                $fields['module_id'] = (string) $moduleId;
            }
            if ($sessionId !== null) {
                $fields['session_id'] = (string) $sessionId;
            }
            if ($moduleName !== null) {
                $fields['module_name'] = (string) $moduleName;
            }
            if ($sessionName !== null) {
                $fields['session_name'] = (string) $sessionName;
            }

            $response = $request->post("{$this->baseUrl}/ingest/upload", $fields);

            if ($response->successful()) {
                Log::info("[AI Ingestion] Ingested files for diploma {$diplomaId}: " . $response->body());
                return [
                    'ok' => true,
                    'data' => $response->json(),
                ];
            }

            Log::error("[AI Ingestion] Error status {$response->status()}: " . $response->body());
            return [
                'ok' => false,
                'status' => $response->status(),
                'message' => $response->body(),
            ];
        } catch (\Throwable $e) {
            Log::error("[AI Ingestion] Exception during HTTP call: " . $e->getMessage());
            return [
                'ok' => false,
                'message' => $e->getMessage(),
            ];
        }
    }
}
