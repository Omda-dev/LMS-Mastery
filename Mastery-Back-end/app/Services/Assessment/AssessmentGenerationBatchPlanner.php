<?php

namespace App\Services\Assessment;

/**
 * Deterministic, pure batch sizing/allocation — no randomness, no I/O.
 *
 * AssessmentGenerationGap exposes two INDEPENDENT projections (topic x
 * difficulty, and question type), each with its own total missing count.
 * Because the AI request contract needs both dimensions of one request to
 * sum to the same total (exactly like a full-blueprint request already
 * does), batchSize is bounded by the SMALLER of the two totals — this
 * guarantees both allocations below can always be filled up to batchSize
 * without inventing a joint topic+difficulty+type cell that nothing in this
 * codebase actually tracks (see AssessmentGenerationGap's docblock). This is
 * the same inherent limitation DeterministicAssemblyService's own two
 * independent preflight checks have; only its backtracking search resolves
 * the true joint constraint, and this planner deliberately does not
 * replicate that search for generation-batch sizing.
 */
final class AssessmentGenerationBatchPlanner
{
    public function plan(AssessmentGenerationGap $gap, int $quotaRemaining, int $maxPerBatch = 5): AssessmentGenerationBatchPlan
    {
        $topicTotal = $gap->topicDifficultyMissingTotal();
        $typeTotal = $gap->typeMissingTotal();

        $batchSize = min(max(0, $quotaRemaining), $maxPerBatch, $topicTotal, $typeTotal);

        if ($batchSize <= 0) {
            return new AssessmentGenerationBatchPlan([], [], 0);
        }

        return new AssessmentGenerationBatchPlan(
            $this->allocate($gap->topicDifficultyGaps, $batchSize),
            $this->allocate($gap->typeGaps, $batchSize),
            $batchSize,
        );
    }

    /**
     * Walks $rows in their existing order — already the blueprint's own row
     * / type-count order (AssessmentGenerationGapService builds both lists by
     * iterating $blueprint->rows / $blueprint->typeCounts directly) — taking
     * min(missing, remaining budget) from each until $total is fully
     * allocated. Blueprint-row priority, never random.
     *
     * @param  list<array<string, mixed>>  $rows  each carries a 'missing' key
     * @return list<array<string, mixed>>  same rows, each with a 'take' key added (only rows with take > 0)
     */
    private function allocate(array $rows, int $total): array
    {
        $allocated = [];
        $budget = $total;

        foreach ($rows as $row) {
            if ($budget <= 0) {
                break;
            }
            if ($row['missing'] <= 0) {
                continue;
            }
            $take = min($row['missing'], $budget);
            $allocated[] = [...$row, 'take' => $take];
            $budget -= $take;
        }

        return $allocated;
    }
}
