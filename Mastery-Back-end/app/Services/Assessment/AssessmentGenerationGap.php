<?php

namespace App\Services\Assessment;

/**
 * The outcome of AssessmentGenerationGapService::compute() — two
 * INDEPENDENT projections of "how many more questions does AI still need to
 * generate", exactly mirroring the two independent preflight checks
 * DeterministicAssemblyService::selectQuestions() and the existing
 * domain/assessmentCoverage.js::computePoolCoverage() already use for
 * assembly-readiness (topic x difficulty, and question type) — never a
 * fabricated 3-dimensional (topic x difficulty x type) figure, because
 * nothing in this codebase (including the blueprint schema itself) actually
 * ties a specific topic/difficulty slot to a specific question type ahead of
 * time; only DeterministicAssemblyService's own backtracking search resolves
 * that at assembly time, and this service does not attempt to replicate it.
 */
final class AssessmentGenerationGap
{
    /**
     * @param  list<array{topic_id: string, topic_name: ?string, difficulty: string, requested: int, approved: int, pending_ai: int, missing: int}>  $topicDifficultyGaps
     * @param  list<array{question_type: string, requested: int, approved: int, pending_ai: int, missing: int}>  $typeGaps
     */
    public function __construct(
        public readonly array $topicDifficultyGaps,
        public readonly array $typeGaps,
    ) {
    }

    public function topicDifficultyMissingTotal(): int
    {
        return array_sum(array_column($this->topicDifficultyGaps, 'missing'));
    }

    public function typeMissingTotal(): int
    {
        return array_sum(array_column($this->typeGaps, 'missing'));
    }

    /**
     * A single display figure for "how many more are still needed" — the
     * larger of the two independent projections (never their sum, which
     * would double count the same underlying shortfall). Progress-endpoint/
     * UI use only; AssessmentGenerationBatchPlanner uses the two totals
     * independently, not this figure, to size a safely-requestable batch.
     */
    public function displayRemaining(): int
    {
        return max($this->topicDifficultyMissingTotal(), $this->typeMissingTotal());
    }

    public function isCovered(): bool
    {
        return $this->topicDifficultyMissingTotal() === 0 && $this->typeMissingTotal() === 0;
    }
}
