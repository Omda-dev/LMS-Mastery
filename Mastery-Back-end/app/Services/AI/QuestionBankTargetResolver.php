<?php

namespace App\Services\AI;

use App\Exceptions\QuestionBankTargetException;
use App\Models\AcademicNode;
use App\Models\AiModule;
use App\Models\Topic;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Maps a canonical Laravel topic (as used in assessment_blueprint_rows.topic_id)
 * to the AI Question Bank generation inputs: diploma slug, module id, session ids.
 *
 * This is the reverse of AcademicModuleController::index(), which builds one
 * Topic per ingested AI module via:
 *     Topic::firstOrCreate(
 *         ['diploma_node_id' => <node>, 'name' => <module_name>],
 *         ['kind' => 'topic', 'status' => 'active', 'display_order' => <module_id>],
 *     )
 * so for topics created that way: topic.name == modules.module_name and
 * topic.display_order == modules.module_id.
 *
 * Module resolution is deliberately conservative — it never guesses which AI
 * module a topic means:
 *   - display_order points at a real module AND that module's name equals the
 *     topic name           -> accept (strongest, both signals agree)
 *   - display_order gives nothing usable (0, or points nowhere) but exactly one
 *     module carries the topic name                     -> accept (safe fallback)
 *   - display_order points at a real module whose name differs, or more than one
 *     module carries the topic name, or nothing matches -> throw
 *     (module_mismatch / ambiguous_module / no_module) rather than generate
 *     against a possibly-wrong module.
 *
 * No mapping table, no changes to stored topics or modules.
 */
class QuestionBankTargetResolver
{
    public function __construct(private readonly DiplomaSlugResolver $slugResolver)
    {
    }

    /**
     * @param  list<string>  $requestedSessionIds  optional subset of the module's
     *                                              sessions (Phase 3 passes the
     *                                              blueprint row's session_ids)
     *
     * @throws QuestionBankTargetException
     */
    public function forTopic(Topic $topic, array $requestedSessionIds = []): QuestionBankTarget
    {
        $diplomaNode = $this->diplomaNodeFor($topic);
        $slug = $this->slugResolver->forNode($diplomaNode);

        $module = $this->resolveModule($topic, $slug);
        $moduleId = (int) $module->module_id;

        $moduleSessionIds = DB::table('sessions_chatbot')
            ->where('diploma_id', $module->diploma_id)
            ->where('module_id', $moduleId)
            ->orderBy('session_id')
            ->pluck('session_id')
            ->map(fn ($id) => (string) $id)
            ->all();

        $sessionIds = $this->resolveSessionIds($requestedSessionIds, $moduleSessionIds, (string) $moduleId);

        return new QuestionBankTarget(
            diplomaId: $slug,
            moduleId: (string) $moduleId,
            moduleName: (string) ($module->module_name ?? $topic->name),
            sessionIds: $sessionIds,
        );
    }

    private function diplomaNodeFor(Topic $topic): AcademicNode
    {
        $node = $topic->diploma_node_id
            ? AcademicNode::query()->find($topic->diploma_node_id)
            : null;

        if (! $node || $node->level !== 'diploma') {
            throw QuestionBankTargetException::noDiplomaNode((string) $topic->id);
        }

        return $node;
    }

    private function resolveModule(Topic $topic, string $slug): AiModule
    {
        /** @var Collection<int, AiModule> $modules */
        $modules = AiModule::query()->where('diploma_id', $slug)->get();

        if ($modules->isEmpty()) {
            throw QuestionBankTargetException::noModule($slug, (string) $topic->name);
        }

        $topicName = trim((string) $topic->name);
        $order = (int) $topic->display_order;

        $byOrder = $order > 0
            ? $modules->firstWhere('module_id', $order)
            : null;

        /** @var Collection<int, AiModule> $byName */
        $byName = $topicName !== ''
            ? $modules->filter(fn (AiModule $m) => trim((string) $m->module_name) === $topicName)->values()
            : collect();

        // Strongest match: display_order and name agree.
        if ($byOrder && trim((string) $byOrder->module_name) === $topicName && $topicName !== '') {
            return $byOrder;
        }

        // display_order points at a real module — but it is not confirmed by name.
        if ($byOrder) {
            $byOrderName = trim((string) $byOrder->module_name);

            // A different module carries the topic name => genuine conflict.
            $nameElsewhere = $byName->first(fn (AiModule $m) => (int) $m->module_id !== (int) $byOrder->module_id);
            if ($nameElsewhere) {
                throw QuestionBankTargetException::moduleMismatch(
                    $topicName,
                    "module id {$order} is \"{$byOrderName}\" but the topic name matches module id {$nameElsewhere->module_id}"
                );
            }

            // No module carries the topic name to confirm the id => cannot be sure.
            if ($topicName !== '' && $byOrderName !== $topicName) {
                throw QuestionBankTargetException::moduleMismatch(
                    $topicName,
                    "module id {$order} is \"{$byOrderName}\" and no module carries the topic name"
                );
            }
        }

        // No usable order signal — rely on a unique name match.
        if ($byName->count() === 1) {
            return $byName->first();
        }

        if ($byName->count() > 1) {
            throw QuestionBankTargetException::ambiguousModule($topicName, $byName->count());
        }

        // Name unavailable but display_order resolves to exactly one real module.
        if ($topicName === '' && $byOrder) {
            return $byOrder;
        }

        throw QuestionBankTargetException::noModule($slug, $topicName);
    }

    /**
     * @param  list<string>  $requested
     * @param  list<string>  $moduleSessionIds
     * @return list<string>
     */
    private function resolveSessionIds(array $requested, array $moduleSessionIds, string $moduleId): array
    {
        $requested = array_values(array_unique(array_map('strval', array_filter($requested, fn ($v) => $v !== null && $v !== ''))));

        if ($requested === []) {
            // Empty => the service generates across all of the module's sessions.
            return [];
        }

        $valid = array_values(array_intersect($requested, $moduleSessionIds));

        if ($valid === []) {
            throw QuestionBankTargetException::sessionsOutsideModule($moduleId, $requested);
        }

        return $valid;
    }
}
