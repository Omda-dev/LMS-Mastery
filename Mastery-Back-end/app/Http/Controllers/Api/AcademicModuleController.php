<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AcademicNode;
use App\Models\AiModule;
use App\Models\ChatbotSession;
use App\Models\Topic;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AcademicModuleController extends Controller
{
    /**
     * Mirrors the exact slug the AI ingestion pipeline computes from a
     * diploma's title (LearningMaterialController::store()'s
     * `strtolower(str_replace(' ', '_', $diploma->title))`), so an
     * AiModule.diploma_id slug (e.g. "full_stack") can be matched back to
     * its AcademicNode. Comparing against `strtolower($title)` alone (the
     * previous behavior) never matched any multi-word title, since spaces
     * were never converted to underscores — only single-word diplomas like
     * "AI" happened to work by coincidence.
     */
    private static function diplomaSlug(string $title): string
    {
        return strtolower(str_replace(' ', '_', $title));
    }

    public function index(Request $request): JsonResponse
    {
        $diplomaFilter = $request->query('diploma_id') ?? $request->query('diploma_node_id');

        $targetDiplomaNode = null;
        if ($diplomaFilter) {
            $targetDiplomaNode = AcademicNode::query()
                ->where('level', 'diploma')
                ->where(function ($q) use ($diplomaFilter) {
                    $q->where('id', $diplomaFilter)
                        ->orWhere('title', $diplomaFilter);
                })
                ->first();
        }

        $modulesQuery = AiModule::query();
        if ($targetDiplomaNode) {
            $modulesQuery->where(function ($q) use ($targetDiplomaNode) {
                $q->where('diploma_id', self::diplomaSlug($targetDiplomaNode->title))
                    ->orWhere('diploma_id', (string) $targetDiplomaNode->id);
            });
        } elseif ($diplomaFilter) {
            $modulesQuery->where('diploma_id', $diplomaFilter);
        }

        $modules = $modulesQuery->orderBy('module_id')->get();

        $diplomaNodes = AcademicNode::query()
            ->where('level', 'diploma')
            ->get()
            ->keyBy(fn ($node) => self::diplomaSlug($node->title));

        $result = $modules->map(function ($module) use ($diplomaNodes) {
            $diplomaKey = strtolower((string) $module->diploma_id);
            $diplomaNode = $diplomaNodes->get($diplomaKey) ?? $diplomaNodes->first(fn ($n) => (string) $n->id === (string) $module->diploma_id);

            // Ensure a matching Topic record exists so topic_id is a valid UUID for blueprints
            $topic = Topic::query()->firstOrCreate(
                [
                    'diploma_node_id' => $diplomaNode?->id,
                    'name' => $module->module_name,
                ],
                [
                    'kind' => 'topic',
                    'status' => 'active',
                    'display_order' => $module->module_id,
                ]
            );

            // Fetch sessions for this module from sessions_chatbot
            $sessions = ChatbotSession::query()
                ->where('diploma_id', $module->diploma_id)
                ->where('module_id', $module->module_id)
                ->orderBy('session_id')
                ->get()
                ->map(fn ($s) => [
                    'id' => (string) $s->session_id,
                    'session_id' => (string) $s->session_id,
                    'name' => $s->session_name,
                    'title' => $s->session_name,
                ]);

            return [
                'id' => $topic->id,
                'topic_id' => $topic->id,
                'module_id' => $module->module_id,
                'name' => $module->module_name,
                'title' => $module->module_name,
                'diploma_id' => $module->diploma_id,
                'diploma_node_id' => $diplomaNode?->id,
                'sessions' => $sessions->values()->all(),
            ];
        });

        return $this->success(
            $result->values()->all(),
            'Academic modules retrieved successfully'
        );
    }
}
