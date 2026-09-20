<?php

namespace App\Services\Assessment;

/**
 * A single, self-consistent generation request for one batch: both
 * allocations sum to exactly `batchSize` BY CONSTRUCTION (see
 * AssessmentGenerationBatchPlanner::allocate()'s two-pass shortfall-then-
 * top-up algorithm) — the same invariant the AI request contract already
 * requires of a full-blueprint request (BlueprintInspector::reasons()'s
 * rowItems === typeItems), just satisfied for a smaller, quota-bounded
 * slice instead of the whole blueprint, even when the two independent
 * coverage dimensions (topic x difficulty, question type) have unequal
 * missing totals.
 */
final class AssessmentGenerationBatchPlan
{
    /**
     * @param  list<array{topic_id: string, topic_name: ?string, difficulty: string, requested: int, approved: int, pending_ai: int, missing: int, take: int}>  $topicDifficultyAllocations
     * @param  list<array{question_type: string, requested: int, approved: int, pending_ai: int, missing: int, take: int}>  $typeAllocations
     * @param  list<array{topic_id: string, topic_name: ?string, difficulty: string, question_type: string, requested: int, available: int, missing: int, take: int}>  $jointAllocations
     */
    public function __construct(
        public readonly array $topicDifficultyAllocations,
        public readonly array $typeAllocations,
        public readonly int $batchSize,
        public readonly array $jointAllocations = [],
    ) {
    }

    public function isEmpty(): bool
    {
        return $this->batchSize <= 0;
    }
}
