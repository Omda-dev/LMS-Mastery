<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AcademicNode;
use App\Models\AiModule;
use App\Models\ChatbotSession;
use App\Models\Topic;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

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

        // Resolve every module's diploma node up front (same lookup the
        // previous per-module loop performed), keyed by moduleIdentityKey()
        // so the two batch lookups below can be built from the full module
        // set in one pass each instead of one round trip per module.
        $moduleDiplomaNodeIds = [];
        foreach ($modules as $module) {
            $diplomaKey = strtolower((string) $module->diploma_id);
            $diplomaNode = $diplomaNodes->get($diplomaKey)
                ?? $diplomaNodes->first(fn ($n) => (string) $n->id === (string) $module->diploma_id);
            $moduleDiplomaNodeIds[self::moduleIdentityKey($module)] = $diplomaNode?->id;
        }

        $topicIdsByModule = $this->resolveModuleTopicIds($modules, $moduleDiplomaNodeIds);
        $sessionsByModule = $this->sessionsForModules($modules);

        $result = $modules->map(function ($module) use ($moduleDiplomaNodeIds, $topicIdsByModule, $sessionsByModule) {
            $identityKey = self::moduleIdentityKey($module);
            $sessions = $sessionsByModule->get($identityKey, collect());

            return [
                'id' => $topicIdsByModule[$identityKey],
                'topic_id' => $topicIdsByModule[$identityKey],
                'module_id' => $module->module_id,
                'name' => $module->module_name,
                'title' => $module->module_name,
                'diploma_id' => $module->diploma_id,
                'diploma_node_id' => $moduleDiplomaNodeIds[$identityKey],
                'sessions' => $sessions->values()->all(),
            ];
        });

        return $this->success(
            $result->values()->all(),
            'Academic modules retrieved successfully'
        );
    }

    /**
     * Batched replacement for the previous per-module
     * Topic::firstOrCreate(...) call. A module's topic_id must be a real,
     * persisted Topic row (blueprint rows save this id as an actual FK —
     * see AssessmentBlueprintRow::topic_id), so the "ensure it exists"
     * write cannot simply be dropped from this read path; it's batched
     * instead of issued once per module:
     *
     *   1. One query fetches every Topic that already matches a needed
     *      (diploma_node_id, name) pair — the exact same match key
     *      firstOrCreate() used.
     *   2. Whatever's still missing is created with a single bulk INSERT
     *      instead of N individual ones.
     *
     * Modules are processed in their existing module_id order, and a
     * match key is only recorded on its FIRST occurrence — reproducing
     * firstOrCreate()'s own behavior when two modules resolve to the
     * identical (diploma_node_id, name) key (e.g. both have no matching
     * diploma node and share a name): whichever module is encountered
     * first "creates" the row (using its own module_id for
     * display_order), and every other module just finds it — never a
     * second, duplicate Topic row.
     *
     * @param  Collection<int, AiModule>  $modules
     * @param  array<string, ?string>  $moduleDiplomaNodeIds  moduleIdentityKey() => diploma_node_id
     * @return array<string, string>  moduleIdentityKey() => topic_id
     */
    private function resolveModuleTopicIds(Collection $modules, array $moduleDiplomaNodeIds): array
    {
        if ($modules->isEmpty()) {
            return [];
        }

        $neededTopics = [];
        foreach ($modules as $module) {
            $diplomaNodeId = $moduleDiplomaNodeIds[self::moduleIdentityKey($module)];
            $matchKey = self::topicMatchKey($diplomaNodeId, $module->module_name);
            $neededTopics[$matchKey] ??= [
                'diploma_node_id' => $diplomaNodeId,
                'name' => $module->module_name,
                'display_order' => $module->module_id,
            ];
        }

        $diplomaNodeIds = array_values(array_unique(array_filter(
            array_column($neededTopics, 'diploma_node_id')
        )));
        $names = array_values(array_unique(array_column($neededTopics, 'name')));
        $needsNullDiploma = collect($neededTopics)->contains(fn ($t) => $t['diploma_node_id'] === null);

        $existingByKey = Topic::query()
            ->select(['id', 'diploma_node_id', 'name'])
            ->whereIn('name', $names)
            ->where(function ($q) use ($diplomaNodeIds, $needsNullDiploma) {
                if ($diplomaNodeIds !== []) {
                    $q->whereIn('diploma_node_id', $diplomaNodeIds);
                }
                if ($needsNullDiploma) {
                    $q->orWhereNull('diploma_node_id');
                }
            })
            ->get()
            ->reduce(function (array $carry, Topic $topic) {
                $key = self::topicMatchKey($topic->diploma_node_id, $topic->name);
                $carry[$key] ??= $topic->id;

                return $carry;
            }, []);

        $now = now();
        $rowsToInsert = [];
        $topicIdsByKey = [];

        foreach ($neededTopics as $matchKey => $spec) {
            if (isset($existingByKey[$matchKey])) {
                $topicIdsByKey[$matchKey] = $existingByKey[$matchKey];

                continue;
            }

            $newId = (string) Str::uuid7();
            $topicIdsByKey[$matchKey] = $newId;
            $rowsToInsert[] = [
                'id' => $newId,
                'diploma_node_id' => $spec['diploma_node_id'],
                'name' => $spec['name'],
                'kind' => 'topic',
                'status' => 'active',
                'display_order' => $spec['display_order'],
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        if ($rowsToInsert !== []) {
            Topic::query()->insert($rowsToInsert);
        }

        $topicIdsByModule = [];
        foreach ($modules as $module) {
            $identityKey = self::moduleIdentityKey($module);
            $matchKey = self::topicMatchKey($moduleDiplomaNodeIds[$identityKey], $module->module_name);
            $topicIdsByModule[$identityKey] = $topicIdsByKey[$matchKey];
        }

        return $topicIdsByModule;
    }

    /**
     * Batched replacement for the previous per-module ChatbotSession
     * query — same (diploma_id, module_id) filter and session_id
     * ascending order as before, fetched once for every module in the
     * result set instead of once per module. sessions_chatbot's primary
     * key is (diploma_id, module_id, session_id), so grouping the single
     * batch fetch by "{diploma_id}|{module_id}" reproduces exactly the
     * rows — and, since the base query stays ordered by session_id before
     * grouping, exactly the order — each individual per-module query
     * would have returned.
     *
     * @param  Collection<int, AiModule>  $modules
     * @return Collection<string, Collection<int, array{id: string, session_id: string, name: ?string, title: ?string}>>  keyed by moduleIdentityKey()
     */
    private function sessionsForModules(Collection $modules): Collection
    {
        if ($modules->isEmpty()) {
            return collect();
        }

        $diplomaIds = $modules->pluck('diploma_id')->unique()->values()->all();
        $moduleIds = $modules->pluck('module_id')->unique()->values()->all();

        return ChatbotSession::query()
            ->select(['diploma_id', 'module_id', 'session_id', 'session_name'])
            ->whereIn('diploma_id', $diplomaIds)
            ->whereIn('module_id', $moduleIds)
            ->orderBy('session_id')
            ->get()
            ->groupBy(fn (ChatbotSession $s) => $s->diploma_id.'|'.$s->module_id)
            ->map(fn (Collection $group) => $group->map(fn (ChatbotSession $s) => [
                'id' => (string) $s->session_id,
                'session_id' => (string) $s->session_id,
                'name' => $s->session_name,
                'title' => $s->session_name,
            ]));
    }

    private static function moduleIdentityKey(AiModule $module): string
    {
        return $module->diploma_id.'|'.$module->module_id;
    }

    private static function topicMatchKey(?string $diplomaNodeId, string $name): string
    {
        return ($diplomaNodeId ?? "\0null").'|'.$name;
    }
}
