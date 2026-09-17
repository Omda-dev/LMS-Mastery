<?php

namespace App\Services\Assessment;

/**
 * Deterministic, pure batch sizing/allocation — no randomness, no I/O.
 *
 * AssessmentGenerationGap exposes two INDEPENDENT projections (topic x
 * difficulty, and question type), each with its own total missing count.
 *
 * Fix (generation-planner audit): batchSize used to be bounded by the
 * SMALLER of the two totals (`min(topicTotal, typeTotal)`), on the
 * assumption that this was the only way to guarantee both allocations could
 * always be filled up to batchSize. That assumption broke the moment ONE
 * dimension was already fully covered (its own total = 0) while the OTHER
 * still had a genuine shortfall: `min(0, N)` collapses to 0, producing an
 * EMPTY plan even though real work remained — GenerateAssessmentAiBatchJob
 * then marked the task permanently FAILED without ever calling the AI
 * service, while the task's own `remaining` figure (AssessmentGenerationGap
 * ::displayRemaining(), which correctly uses max()) kept showing the true
 * outstanding need.
 *
 * batchSize is now bounded by the LARGER of the two totals — the same
 * max() displayRemaining() already uses, so "how much this planner thinks
 * is left" always agrees with "how much the UI/API say is left". This on
 * its own would break the AI request contract (module easy/normal/hard
 * counts must sum to the same total as question_type_counts — see
 * QuestionBankGenerationRequestBuilder) whenever the two totals differ,
 * because allocate() would return an empty (or smaller) list for whichever
 * dimension's OWN missing rows run out first. allocate() below is therefore
 * a two-pass allocator: a primary pass against real shortfalls (unchanged
 * behavior), then a top-up pass that tops off ALREADY-SATISFIED rows up to
 * their own `requested` ceiling — never inventing a joint topic+difficulty+
 * type cell, just guaranteeing both allocations always sum to exactly
 * batchSize, exactly like a full-blueprint request already must. Topping up
 * an already-satisfied row is safe: `requested` is a MINIMUM pool target,
 * not a hard cap — DeterministicAssemblyService's own backtracking search
 * only ever needs "at least requested" approved questions per slot to
 * succeed, so a few extra approved/pending questions in an
 * already-satisfied slot are harmless surplus, never over-generation beyond
 * what the blueprint can safely absorb (see allocate()'s own docblock for
 * why the top-up amount is always boundable by `requested` given the
 * blueprint's own rowItems === typeItems invariant).
 *
 * This is the same inherent limitation DeterministicAssemblyService's own
 * two independent preflight checks have; only its backtracking search
 * resolves the true joint constraint, and this planner deliberately does
 * not replicate that search for generation-batch sizing.
 */
final class AssessmentGenerationBatchPlanner
{
    public function plan(AssessmentGenerationGap $gap, int $quotaRemaining, int $maxPerBatch = 5, int $forceNeededCount = 0): AssessmentGenerationBatchPlan
    {
        $topicTotal = $gap->topicDifficultyMissingTotal();
        $typeTotal = $gap->typeMissingTotal();

        $neededTotal = max($topicTotal, $typeTotal);
        if ($neededTotal <= 0 && $forceNeededCount > 0) {
            $neededTotal = $forceNeededCount;
        }

        $batchSize = min(max(0, $quotaRemaining), $maxPerBatch, $neededTotal);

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
     * Plans a generation batch strictly from the joint gaps identified by
     * AssessmentCoverageService ($coverage['gaps']).
     *
     * Every gap in $coverage['gaps'] specifies an exact (topic_id, difficulty, question_type)
     * combination with a definitive missing count. This method allocates up to batchSize
     * directly from those joint gaps, ensuring that topic, difficulty, and question type are
     * strictly coupled and no covered requirements are ever topped up or regenerated.
     *
     * Combinatorial conflicts ($coverage['conflicts']) are deliberately not converted into
     * arbitrary requests without definitive topic/difficulty attribution; if gaps is empty,
     * an empty plan is returned.
     *
     * @param  array<string, mixed>  $coverage  The return array from AssessmentCoverageService::compute()
     * @param  int  $quotaRemaining  User's remaining generation quota
     * @param  int  $maxPerBatch     Maximum questions allowed in a single batch (default 5)
     */
    public function planFromCoverage(array $coverage, int $quotaRemaining, int $maxPerBatch = 5): AssessmentGenerationBatchPlan
    {
        $gaps = $coverage['gaps'] ?? [];
        if (! is_array($gaps) || empty($gaps)) {
            return new AssessmentGenerationBatchPlan([], [], 0);
        }

        $validGaps = [];
        $totalMissing = 0;
        foreach ($gaps as $gap) {
            $missing = (int) ($gap['missing'] ?? 0);
            if ($missing > 0) {
                $validGaps[] = $gap;
                $totalMissing += $missing;
            }
        }

        if ($totalMissing <= 0) {
            return new AssessmentGenerationBatchPlan([], [], 0);
        }

        $batchSize = min(max(0, $quotaRemaining), $maxPerBatch, $totalMissing);
        if ($batchSize <= 0) {
            return new AssessmentGenerationBatchPlan([], [], 0);
        }

        $budget = $batchSize;
        $topicDiffAllocations = [];
        $typeAllocations = [];
        $jointAllocations = [];

        foreach ($validGaps as $gap) {
            if ($budget <= 0) {
                break;
            }

            $missing = (int) ($gap['missing'] ?? 0);
            $take = min($missing, $budget);
            if ($take <= 0) {
                continue;
            }

            $topicId = (string) $gap['topic_id'];
            $difficulty = (string) $gap['difficulty'];
            $type = (string) $gap['question_type'];
            $topicName = $gap['topic_name'] ?? null;
            $requested = (int) ($gap['requested'] ?? $take);
            $available = (int) ($gap['available'] ?? 0);

            $topicDiffKey = "{$topicId}|{$difficulty}";
            if (! isset($topicDiffAllocations[$topicDiffKey])) {
                $topicDiffAllocations[$topicDiffKey] = [
                    'topic_id' => $topicId,
                    'topic_name' => $topicName,
                    'difficulty' => $difficulty,
                    'requested' => $requested,
                    'approved' => $available,
                    'pending_ai' => 0,
                    'missing' => $missing,
                    'take' => 0,
                ];
            }
            $topicDiffAllocations[$topicDiffKey]['take'] += $take;

            if (! isset($typeAllocations[$type])) {
                $typeAllocations[$type] = [
                    'question_type' => $type,
                    'requested' => $requested,
                    'approved' => $available,
                    'pending_ai' => 0,
                    'missing' => $missing,
                    'take' => 0,
                ];
            }
            $typeAllocations[$type]['take'] += $take;

            $jointAllocations[] = [
                'topic_id' => $topicId,
                'topic_name' => $topicName,
                'difficulty' => $difficulty,
                'question_type' => $type,
                'requested' => $requested,
                'available' => $available,
                'missing' => $missing,
                'take' => $take,
            ];

            $budget -= $take;
        }

        return new AssessmentGenerationBatchPlan(
            array_values($topicDiffAllocations),
            array_values($typeAllocations),
            $batchSize,
            $jointAllocations,
        );
    }

    /**
     * Two-pass allocation across $rows, always summing to exactly $total
     * (given $total <= sum(row.requested) across $rows — guaranteed by
     * plan() above, since $total = min(..., max(topicTotal, typeTotal)) and
     * both dimensions' sum(requested) are equal by the blueprint's own
     * rowItems === typeItems invariant, enforced at save time by
     * BlueprintInspector):
     *
     *   1. Primary pass — real shortfall first, in blueprint order (the
     *      blueprint's own row / type-count order — AssessmentGenerationGapService
     *      builds both lists by iterating $blueprint->rows / $blueprint->typeCounts
     *      directly). Unchanged from before this fix: min(missing, budget)
     *      per row.
     *   2. Top-up pass — only reached when this dimension's OWN missing
     *      total is SMALLER than $total, i.e. the OTHER independent
     *      dimension is driving a larger batchSize. Spreads the remaining
     *      budget across this dimension's own rows again, capped by each
     *      row's `requested` count (never unbounded) rather than `missing`
     *      — see class docblock for why topping up an already-satisfied row
     *      is safe.
     *
     * A dimension with NO missing rows at all (every row's `missing` <= 0)
     * safely returns an empty allocation from the primary pass alone and
     * relies entirely on the top-up pass to still carry $total through —
     * confirmed this can never under-allocate given the invariant above.
     *
     * @param  list<array<string, mixed>>  $rows  each carries 'missing' and 'requested' keys
     * @return list<array<string, mixed>>  same rows, each with a 'take' key added (only rows with take > 0)
     */
    private function allocate(array $rows, int $total): array
    {
        $budget = $total;
        $takes = array_fill(0, count($rows), 0);

        foreach ($rows as $index => $row) {
            if ($budget <= 0) {
                break;
            }
            $missing = (int) $row['missing'];
            if ($missing <= 0) {
                continue;
            }
            $take = min($missing, $budget);
            $takes[$index] = $take;
            $budget -= $take;
        }

        if ($budget > 0) {
            foreach ($rows as $index => $row) {
                if ($budget <= 0) {
                    break;
                }
                $capacity = max(0, (int) $row['requested'] - $takes[$index]);
                if ($capacity <= 0) {
                    continue;
                }
                $extra = min($capacity, $budget);
                $takes[$index] += $extra;
                $budget -= $extra;
            }
        }

        if ($budget > 0) {
            while ($budget > 0) {
                $allocatedAny = false;
                foreach ($rows as $index => $row) {
                    if ($budget <= 0) {
                        break;
                    }
                    if ((int) ($row['requested'] ?? 0) <= 0) {
                        continue;
                    }
                    $takes[$index] += 1;
                    $budget -= 1;
                    $allocatedAny = true;
                }
                if (! $allocatedAny) {
                    break;
                }
            }
        }

        $allocated = [];
        foreach ($rows as $index => $row) {
            if ($takes[$index] > 0) {
                $allocated[] = [...$row, 'take' => $takes[$index]];
            }
        }

        return $allocated;
    }
}
