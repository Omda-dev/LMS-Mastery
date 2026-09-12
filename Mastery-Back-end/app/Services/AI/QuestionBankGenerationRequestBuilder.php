<?php

namespace App\Services\AI;

use App\Enums\QuestionType;
use App\Exceptions\QuestionBankGenerationException;
use App\Exceptions\QuestionBankTargetException;
use App\Models\AcademicNode;
use App\Models\Assessment;
use App\Models\Topic;
use App\Services\Assessment\BlueprintInspector;
use Illuminate\Support\Collection;

/**
 * Turns either an assessment's saved blueprint, or a direct multi-topic
 * Question Bank request, into the exact request body the unchanged AI
 * Question Bank service accepts (DirectGenerationRequest). Both callers share
 * the same topic->module resolution and module-list building
 * (resolveModules()/resolveSingleDiploma() below) — reused, never duplicated.
 *
 * Payload shape produced (the minimal, deterministic subset of
 * DirectGenerationRequest):
 *
 *   {
 *     "diploma_id": "<slug>",
 *     "modules": [
 *       { "module_id": "1", "module_name": "...",
 *         "easy": 2, "normal": 1, "hard": 1,
 *         "session_ids": ["1_0", "1_1"] }
 *     ],
 *     "question_type_counts": { "mcq": 5, "true_false": 3, "essay": 2 }
 *   }
 *
 * The service derives total questions and the difficulty distribution from the
 * module counts; sum(question_type_counts) must equal sum(module easy+normal+hard),
 * which the blueprint completeness check / DirectGenerateQuestionsRequest
 * already guarantees once unsupported types are rejected.
 */
class QuestionBankGenerationRequestBuilder
{
    /** Laravel canonical question type => AI Question Bank type. */
    private const TYPE_MAP = [
        'single_choice' => 'mcq',
        'multiple_response' => 'mcq',
        'true_false' => 'true_false',
        'open_response' => 'essay',
    ];

    /** Blueprint types the AI Question Bank cannot generate in V1. */
    private const UNSUPPORTED_TYPES = ['code', 'numeric', 'short_answer'];

    /** Laravel difficulty => AI difficulty (kept here for documentation / reuse). */
    public const DIFFICULTY_MAP = [
        'easy' => 'easy',
        'medium' => 'normal',
        'hard' => 'hard',
    ];

    public function __construct(
        private readonly DiplomaSlugResolver $slugResolver,
        private readonly QuestionBankTargetResolver $targetResolver,
        private readonly BlueprintInspector $inspector,
    ) {
    }

    /**
     * @throws QuestionBankGenerationException
     */
    public function forAssessment(Assessment $assessment): QuestionBankGenerationPlan
    {
        if (! $assessment->isGraded()) {
            throw QuestionBankGenerationException::notGraded();
        }

        $assessment->loadMissing('blueprint.rows.topic', 'blueprint.typeCounts');
        $blueprint = $assessment->blueprint;

        if (! $blueprint || ($reasons = $this->inspector->reasons($assessment)) !== []) {
            throw QuestionBankGenerationException::incompleteBlueprint($reasons ?? ['missing_blueprint']);
        }

        $questionTypeCounts = $this->aiTypeCounts($blueprint->typeCounts);
        $diploma = $this->resolveSingleDiploma($blueprint->rows->pluck('topic'));
        $slug = $this->slugResolver->forNode($diploma);

        [$modules, $rowTargets] = $this->resolveModules($blueprint->rows->map(fn ($row) => [
            'topic' => $row->topic,
            'topic_id' => $row->topic_id,
            'easy' => (int) $row->easy_count,
            'medium' => (int) $row->medium_count,
            'hard' => (int) $row->hard_count,
            'session_ids' => $row->session_ids ?? [],
        ]));

        return new QuestionBankGenerationPlan(
            diploma: $diploma,
            payload: [
                'diploma_id' => $slug,
                'modules' => $modules,
                'question_type_counts' => $questionTypeCounts,
            ],
            rowTargets: $rowTargets,
            totalRequested: array_sum($questionTypeCounts),
        );
    }

    /**
     * Direct Question Bank generation — one or more topics, body-driven, no
     * assessment (Phase QB-UX-3: generalized from the original single-topic
     * shape). Every count is already validated by DirectGenerateQuestionsRequest
     * (non-negative, per-topic subtotal > 0, sum(topic difficulties) ==
     * sum(types), session ids belong to their own topic's module, no coding /
     * unknown types). Difficulty stays per-topic throughout — this method
     * never invents a distribution, it only carries each topic's own counts
     * through to its module entry, exactly like forAssessment() above.
     *
     * @param  list<array{topic_id: string, session_ids: list<string>, difficulty: array{easy: int, medium: int, hard: int}}>  $topics
     * @param  array<string, int>  $types  { mcq, true_false, essay }  (already AI vocab)
     *
     * @throws QuestionBankGenerationException
     * @throws QuestionBankTargetException
     */
    public function forDirectRequest(array $topics, array $types): QuestionBankGenerationPlan
    {
        $topicIds = collect($topics)->pluck('topic_id')->filter()->unique()->values()->all();
        $topicModels = Topic::query()->whereIn('id', $topicIds)->get()->keyBy('id');

        $diploma = $this->resolveSingleDiploma($topicModels->values());
        $slug = $this->slugResolver->forNode($diploma);

        [$modules, $rowTargets] = $this->resolveModules(collect($topics)->map(fn (array $row) => [
            'topic' => $topicModels->get($row['topic_id']),
            'topic_id' => $row['topic_id'],
            'easy' => (int) ($row['difficulty']['easy'] ?? 0),
            'medium' => (int) ($row['difficulty']['medium'] ?? 0),
            'hard' => (int) ($row['difficulty']['hard'] ?? 0),
            'session_ids' => $row['session_ids'] ?? [],
        ]));

        $questionTypeCounts = array_filter([
            'mcq' => (int) ($types['mcq'] ?? 0),
            'true_false' => (int) ($types['true_false'] ?? 0),
            'essay' => (int) ($types['essay'] ?? 0),
        ], static fn (int $v): bool => $v > 0);

        return new QuestionBankGenerationPlan(
            diploma: $diploma,
            payload: [
                'diploma_id' => $slug,
                'modules' => $modules,
                'question_type_counts' => $questionTypeCounts,
            ],
            rowTargets: $rowTargets,
            totalRequested: array_sum($questionTypeCounts),
        );
    }

    /**
     * @return array<string, int>  non-zero AI type => count
     */
    private function aiTypeCounts(Collection $typeCounts): array
    {
        $out = ['mcq' => 0, 'true_false' => 0, 'essay' => 0];
        $unsupported = [];

        foreach ($typeCounts as $typeCount) {
            $type = $typeCount->question_type instanceof QuestionType
                ? $typeCount->question_type->value
                : (string) $typeCount->question_type;
            $count = (int) $typeCount->item_count;

            if ($count <= 0) {
                continue;
            }

            if (! isset(self::TYPE_MAP[$type])) {
                $unsupported[] = $type; // code / numeric / short_answer / anything future
                continue;
            }

            $out[self::TYPE_MAP[$type]] += $count;
        }

        if ($unsupported !== []) {
            throw QuestionBankGenerationException::unsupportedTypes(array_values(array_unique($unsupported)));
        }

        return array_filter($out, static fn (int $v): bool => $v > 0);
    }

    /**
     * @param  iterable<Topic|null>  $topics
     */
    private function resolveSingleDiploma(iterable $topics): AcademicNode
    {
        $diplomaNodeIds = collect($topics)
            ->map(fn (?Topic $topic) => $topic?->diploma_node_id)
            ->filter()
            ->unique()
            ->values();

        if ($diplomaNodeIds->isEmpty()) {
            throw QuestionBankGenerationException::topicResolutionFailed(
                collect($topics)->map(fn (?Topic $topic) => [
                    'topic_id' => $topic?->id,
                    'reason' => 'no_diploma_node',
                ])->all()
            );
        }

        if ($diplomaNodeIds->count() > 1) {
            throw QuestionBankGenerationException::mixedDiplomas();
        }

        $node = AcademicNode::query()
            ->where('level', 'diploma')
            ->find($diplomaNodeIds->first());

        if (! $node) {
            throw QuestionBankGenerationException::topicResolutionFailed([
                ['reason' => 'diploma_node_missing', 'diploma_node_id' => $diplomaNodeIds->first()],
            ]);
        }

        return $node;
    }

    /**
     * Shared by forAssessment() (blueprint rows) and forDirectRequest() (direct
     * multi-topic selections) — the one place that turns "a topic with its own
     * difficulty counts and session scope" into an AI module entry, so neither
     * caller duplicates topic->module resolution.
     *
     * @param  iterable<array{topic: Topic|null, topic_id: ?string, easy: int, medium: int, hard: int, session_ids: list<string>}>  $entries
     * @return array{0: list<array<string, mixed>>, 1: array<string, Topic>}
     */
    private function resolveModules(iterable $entries): array
    {
        $modules = [];
        $rowTargets = [];
        $failures = [];

        foreach ($entries as $entry) {
            $topic = $entry['topic'];

            if (! $topic) {
                $failures[] = ['topic_id' => $entry['topic_id'] ?? null, 'reason' => 'topic_missing'];
                continue;
            }

            try {
                $target = $this->targetResolver->forTopic($topic, $entry['session_ids'] ?? []);
            } catch (QuestionBankTargetException $e) {
                $failures[] = [
                    'topic_id' => $topic->id,
                    'topic' => $topic->name,
                    'reason' => $e->reason,
                    'detail' => $e->getMessage(),
                ];
                continue;
            }

            if (isset($rowTargets[$target->moduleId])) {
                throw QuestionBankGenerationException::duplicateModule($target->moduleId, [
                    $rowTargets[$target->moduleId]->id,
                    $topic->id,
                ]);
            }

            $modules[] = [
                'module_id' => $target->moduleId,
                'module_name' => $target->moduleName,
                'easy' => (int) $entry['easy'],
                'normal' => (int) $entry['medium'],
                'hard' => (int) $entry['hard'],
                'session_ids' => $target->sessionIds,
            ];
            $rowTargets[$target->moduleId] = $topic;
        }

        if ($failures !== []) {
            throw QuestionBankGenerationException::topicResolutionFailed($failures);
        }

        return [$modules, $rowTargets];
    }
}
