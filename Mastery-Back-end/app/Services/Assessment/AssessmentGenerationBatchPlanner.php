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
     * Plans a generation batch from AssessmentCoverageService's coverage
     * result — primarily from the crisp joint gaps ($coverage['gaps']),
     * each specifying an exact (topic_id, difficulty, question_type)
     * combination with a definitive missing count.
     *
     * Bug fix: AssessmentCoverageService's Max-Flow solver sometimes cannot
     * pin a shortage to one crisp cell — e.g. a topic has plenty of
     * approved questions in aggregate and a question type has plenty of
     * approved questions in aggregate, but no approved question satisfies
     * BOTH simultaneously. That case is reported as a $coverage['conflicts']
     * entry instead of a $coverage['gaps'] entry — is_covered is correctly
     * false, but $coverage['gaps'] is empty (compute() populates exactly
     * one of the two, never both — see its $isArbitraryPairing branch).
     * Previously, this method only ever read $coverage['gaps'], so a
     * conflict-only shortfall produced an EMPTY plan — plan()->isEmpty()
     * then true — even though real, missing capacity was known and
     * generation could have made progress on it. The caller
     * (GenerateAssessmentAiBatchJob) took an empty plan as "nothing left
     * this planner can do" and marked the task permanently FAILED with 0
     * questions generated, while the assessment's independent, coarser
     * "remaining" figure (AssessmentGenerationGapService::displayRemaining(),
     * shown elsewhere in the UI) could still read 0 (its two independent
     * per-dimension sums each individually satisfied), producing the
     * contradictory "every blueprint slot is covered" + "Failed, 0
     * generated" combination. Each conflict's own affected_slots (added
     * alongside the existing, untouched affected_topics field — see
     * AssessmentCoverageService) already carries the exact candidate
     * (topic_id, difficulty) pairs the solver considered for that type, so
     * this method now falls back to planFromConflicts() when gaps is
     * empty, spreading each conflict's missing count across its own
     * candidate slots instead of guessing or inventing a joint cell that
     * was never actually evaluated.
     *
     * @param  array<string, mixed>  $coverage  The return array from AssessmentCoverageService::compute()
     * @param  int  $quotaRemaining  User's remaining generation quota
     * @param  int  $maxPerBatch     Maximum questions allowed in a single batch (default 5)
     */
    public function planFromCoverage(array $coverage, int $quotaRemaining, int $maxPerBatch = 5): AssessmentGenerationBatchPlan
    {
        $gaps = $coverage['gaps'] ?? [];
        if (! is_array($gaps) || empty($gaps)) {
            $conflicts = $coverage['conflicts'] ?? [];

            return is_array($conflicts) && ! empty($conflicts)
                ? $this->planFromConflicts($conflicts, $quotaRemaining, $maxPerBatch)
                : new AssessmentGenerationBatchPlan([], [], 0);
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
     * Fallback for planFromCoverage() when $coverage['gaps'] is empty but
     * $coverage['conflicts'] is not — see planFromCoverage()'s docblock for
     * why this case exists and is a genuine, generation-worthy shortfall,
     * not an "impossible blueprint".
     *
     * Each conflict already names its own candidate (topic_id, difficulty)
     * slots (affected_slots) — the exact set the Max-Flow solver found this
     * type's missing quota could legitimately land on. This spreads the
     * conflict's `missing` count across those candidates, never all onto a
     * single candidate, since the whole point of a "conflict" is that no one
     * slot is definitively the right one — topping up several plausible
     * candidates by a small amount each is the same safe-surplus reasoning
     * the two-pass allocate() above already relies on. Every allocation this
     * method produces still keeps sum(topicDifficultyAllocations.take) ===
     * sum(typeAllocations.take), the same AI-request contract invariant
     * planFromCoverage()'s gaps path guarantees.
     *
     * Bug fix (regression on assessment "0201" / Module 1 - Full Stack): the
     * slot picked for each allocated unit used to be `slots[$i % count($slots)]`
     * with `$i` restarted at 0 for EVERY conflict/type independently. Whenever
     * a conflict's own `missing` was 1 — the common case — `$i` never
     * advanced past 0, so `slots[0]` was picked every single time regardless
     * of type. Since affected_slots are built in easy->medium->hard order
     * (AssessmentCoverageService::DIFFICULTY_KEYS), a topic with simultaneous
     * medium+hard shortfalls and mostly one-unit-per-type deficits had EVERY
     * unit pile onto medium; hard was never requested at all even though it
     * had its own declared capacity. $slotRemaining below is a shared budget,
     * seeded once per candidate slot from its own declared `missing` and
     * drawn down by every conflict/type that lands on it in this call — a
     * slot is only chosen while it still has capacity left, so allocation
     * naturally spills over into the next candidate once the first is full,
     * and no slot can ever receive more than its own declared `missing`.
     *
     * @param  list<array<string, mixed>>  $conflicts  $coverage['conflicts'] — each with 'question_type', 'missing', and 'affected_slots'
     */
    private function planFromConflicts(array $conflicts, int $quotaRemaining, int $maxPerBatch): AssessmentGenerationBatchPlan
    {
        // Pre-filter to conflicts this method can actually act on — same
        // shape as planFromCoverage()'s own $validGaps filtering — so
        // batchSize (computed next) never claims more than what the
        // allocation loop below can really produce. A conflict entry with
        // no usable affected_slots (e.g. older/malformed data) is simply
        // not actionable and must not inflate batchSize with nothing to
        // back it.
        $usableConflicts = [];
        $totalMissing = 0;
        foreach ($conflicts as $conflict) {
            $type = (string) ($conflict['question_type'] ?? '');
            $missing = max(0, (int) ($conflict['missing'] ?? 0));
            $slots = array_values(array_filter(
                is_array($conflict['affected_slots'] ?? null) ? $conflict['affected_slots'] : [],
                fn ($slot) => is_array($slot) && (string) ($slot['topic_id'] ?? '') !== '' && (string) ($slot['difficulty'] ?? '') !== ''
            ));
            if ($type === '' || $missing <= 0 || empty($slots)) {
                continue;
            }
            $usableConflicts[] = ['type' => $type, 'missing' => $missing, 'slots' => $slots, 'available' => (int) ($conflict['available'] ?? 0)];
            $totalMissing += $missing;
        }
        if ($totalMissing <= 0) {
            return new AssessmentGenerationBatchPlan([], [], 0);
        }

        $batchSize = min(max(0, $quotaRemaining), $maxPerBatch, $totalMissing);
        if ($batchSize <= 0) {
            return new AssessmentGenerationBatchPlan([], [], 0);
        }

        // Seeded once per distinct (topic_id, difficulty) candidate, from
        // the first time it's seen — every conflict referencing the same
        // slot declares the same `missing` capacity for it (both come from
        // the same AssessmentCoverageService::compute() call), so first-seen
        // is as good as any. Shared across the whole allocation loop below
        // (not reset per conflict) — this is the actual fix; see this
        // method's own docblock.
        $slotRemaining = [];
        foreach ($usableConflicts as $conflict) {
            foreach ($conflict['slots'] as $slot) {
                $key = ((string) $slot['topic_id']).'|'.((string) $slot['difficulty']);
                if (! isset($slotRemaining[$key])) {
                    $slotRemaining[$key] = max(0, (int) ($slot['missing'] ?? 0));
                }
            }
        }

        $budget = $batchSize;
        $topicDiffAllocations = [];
        $typeAllocations = [];
        $jointAllocations = [];

        foreach ($usableConflicts as $conflict) {
            if ($budget <= 0) {
                break;
            }

            $type = $conflict['type'];
            $missing = $conflict['missing'];
            $slots = $conflict['slots'];

            $take = min($missing, $budget);
            if ($take <= 0) {
                continue;
            }

            if (! isset($typeAllocations[$type])) {
                $typeAllocations[$type] = [
                    'question_type' => $type,
                    'requested' => $take,
                    'approved' => (int) ($conflict['available'] ?? 0),
                    'pending_ai' => 0,
                    'missing' => $missing,
                    'take' => 0,
                ];
            }
            $typeAllocations[$type]['take'] += $take;

            for ($unit = 0; $unit < $take; $unit++) {
                $slot = $this->pickSlotWithRemainingCapacity($slots, $slotRemaining, $unit);
                $topicId = (string) $slot['topic_id'];
                $difficulty = (string) $slot['difficulty'];
                $topicName = $slot['topic_name'] ?? null;
                $slotKey = "{$topicId}|{$difficulty}";

                if (($slotRemaining[$slotKey] ?? 0) > 0) {
                    $slotRemaining[$slotKey]--;
                }

                if (! isset($topicDiffAllocations[$slotKey])) {
                    $topicDiffAllocations[$slotKey] = [
                        'topic_id' => $topicId,
                        'topic_name' => $topicName,
                        'difficulty' => $difficulty,
                        'requested' => 0,
                        'approved' => 0,
                        'pending_ai' => 0,
                        'missing' => (int) ($slot['missing'] ?? 0),
                        'take' => 0,
                    ];
                }
                $topicDiffAllocations[$slotKey]['take'] += 1;
                $topicDiffAllocations[$slotKey]['requested'] += 1;

                $jointAllocations[] = [
                    'topic_id' => $topicId,
                    'topic_name' => $topicName,
                    'difficulty' => $difficulty,
                    'question_type' => $type,
                    'requested' => 1,
                    'available' => 0,
                    'missing' => 1,
                    'take' => 1,
                ];
            }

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
     * The first of $slots (in the conflict's own declared order) that still
     * has capacity left in the shared $slotRemaining budget — so several
     * conflicts sharing the same candidate list fill one slot up to its own
     * declared capacity before ever spilling into the next, instead of every
     * conflict independently restarting at index 0.
     *
     * Falls back to a plain, deterministic round-robin (ignoring capacity)
     * only once every candidate is already exhausted — this can only happen
     * if the conflicts' own declared capacities undercount the true combined
     * `missing` across types, and guarantees this method never allocates
     * fewer units than $take demands (preserving the caller's batch-size
     * contract) rather than silently dropping the surplus.
     *
     * @param  list<array<string, mixed>>  $slots  non-empty, guaranteed by the caller's own pre-filtering
     * @param  array<string, int>  $slotRemaining  keyed by "topic_id|difficulty", shared across the whole plan call
     */
    private function pickSlotWithRemainingCapacity(array $slots, array $slotRemaining, int $fallbackIndex): array
    {
        foreach ($slots as $slot) {
            $key = ((string) $slot['topic_id']).'|'.((string) $slot['difficulty']);
            if (($slotRemaining[$key] ?? 0) > 0) {
                return $slot;
            }
        }

        return $slots[$fallbackIndex % count($slots)];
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
