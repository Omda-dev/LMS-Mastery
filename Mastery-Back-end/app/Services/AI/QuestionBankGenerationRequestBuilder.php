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
 * Turns a graded assessment's saved blueprint into the exact request body the
 * unchanged AI Question Bank service accepts (DirectGenerationRequest), reusing
 * the Phase 2 resolvers and never duplicating their logic.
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
 * which the blueprint completeness check already guarantees once unsupported
 * types are rejected.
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
        $diploma = $this->resolveSingleDiploma($blueprint->rows);
        $slug = $this->slugResolver->forNode($diploma);

        [$modules, $rowTargets] = $this->resolveModules($blueprint->rows);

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
     * Direct Question Bank generation — one topic, body-driven, no assessment.
     * Counts are already validated by DirectGenerateQuestionsRequest
     * (non-negative, sum(difficulty) == sum(types), no coding / unknown types).
     *
     * @param  list<string>  $sessionIds     sessions_chatbot ids for this topic's module
     * @param  array<string, int>  $difficulty  { easy, medium, hard }  (frontend vocab)
     * @param  array<string, int>  $types       { mcq, true_false, essay }  (already AI vocab)
     *
     * @throws QuestionBankGenerationException
     * @throws \App\Exceptions\QuestionBankTargetException
     */
    public function forDirectRequest(Topic $topic, array $sessionIds, array $difficulty, array $types): QuestionBankGenerationPlan
    {
        $diploma = $this->diplomaNodeForTopic($topic);
        $target = $this->targetResolver->forTopic($topic, $sessionIds);

        $questionTypeCounts = array_filter([
            'mcq' => (int) ($types['mcq'] ?? 0),
            'true_false' => (int) ($types['true_false'] ?? 0),
            'essay' => (int) ($types['essay'] ?? 0),
        ], static fn (int $v): bool => $v > 0);

        return new QuestionBankGenerationPlan(
            diploma: $diploma,
            payload: [
                'diploma_id' => $target->diplomaId,
                'modules' => [[
                    'module_id' => $target->moduleId,
                    'module_name' => $target->moduleName,
                    'easy' => (int) ($difficulty['easy'] ?? 0),
                    'normal' => (int) ($difficulty['medium'] ?? 0),   // frontend "medium" -> AI "normal"
                    'hard' => (int) ($difficulty['hard'] ?? 0),
                    'session_ids' => $target->sessionIds,
                ]],
                'question_type_counts' => $questionTypeCounts,
            ],
            rowTargets: [$target->moduleId => $topic],
            totalRequested: array_sum($questionTypeCounts),
        );
    }

    private function diplomaNodeForTopic(Topic $topic): AcademicNode
    {
        $node = $topic->diploma_node_id
            ? AcademicNode::query()->where('level', 'diploma')->find($topic->diploma_node_id)
            : null;

        if (! $node) {
            throw QuestionBankGenerationException::topicResolutionFailed([
                ['topic_id' => $topic->id, 'reason' => 'no_diploma_node'],
            ]);
        }

        return $node;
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

    private function resolveSingleDiploma(Collection $rows): AcademicNode
    {
        $diplomaNodeIds = $rows
            ->map(fn ($row) => $row->topic?->diploma_node_id)
            ->filter()
            ->unique()
            ->values();

        if ($diplomaNodeIds->isEmpty()) {
            throw QuestionBankGenerationException::topicResolutionFailed(
                $rows->map(fn ($row) => [
                    'topic_id' => $row->topic_id,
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
     * @return array{0: list<array<string, mixed>>, 1: array<string, \App\Models\Topic>}
     */
    private function resolveModules(Collection $rows): array
    {
        $modules = [];
        $rowTargets = [];
        $failures = [];

        foreach ($rows as $row) {
            $topic = $row->topic;

            if (! $topic) {
                $failures[] = ['topic_id' => $row->topic_id, 'reason' => 'topic_missing'];
                continue;
            }

            try {
                $target = $this->targetResolver->forTopic($topic, $row->session_ids ?? []);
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
                'easy' => (int) $row->easy_count,
                'normal' => (int) $row->medium_count,
                'hard' => (int) $row->hard_count,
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
