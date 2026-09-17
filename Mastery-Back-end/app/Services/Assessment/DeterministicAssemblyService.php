<?php

namespace App\Services\Assessment;

use App\Enums\QuestionStatus;
use App\Exceptions\BankGapException;
use App\Models\AssemblyRun;
use App\Models\Assessment;
use App\Models\AssessmentDeliveryScope;
use App\Models\AssessmentForm;
use App\Models\AssessmentFormQuestion;
use App\Models\Attempt;
use App\Models\ItemExposure;
use App\Models\Question;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Constraints enforced by selectQuestions()/search() — documented here before
 * the search-hang fix below, and preserved unchanged by it (see the
 * Form-Assembly-hang audit/fix report for the full investigation):
 *
 *   1. Topic requirement: each slot has a fixed topic_id (from its blueprint
 *      row); only a candidate with that exact topic_id may fill it.
 *   2. Difficulty quota: each slot has a fixed difficulty (easy/medium/hard),
 *      with the number of slots per (topic, difficulty) fixed by the
 *      blueprint row's own easy_count/medium_count/hard_count.
 *   3. Question type quota: a single global count per canonical type, shared
 *      across every slot regardless of topic/difficulty; a full assignment
 *      must consume every type's quota down to exactly zero.
 *   4. Unique question ids within one form: the same specific Question can
 *      never fill two slots in the same form.
 *   5. Assigned-mark behaviour: when the blueprint has a mark allocation for
 *      a slot's difficulty, EVERY candidate contributes that fixed amount
 *      regardless of its own mark — the mark belongs to the slot, not the
 *      question. Falls back to the candidate's own default_points otherwise.
 *   6. Exact total marks: a complete assignment is only valid if the summed
 *      contributions equal the blueprint's total_marks (within floating
 *      point tolerance).
 *   7. Exposure ordering: among candidates that are otherwise interchangeable
 *      for a slot, the least-exposed-so-far question is preferred first.
 *   8. Deterministic seed ordering: ties in exposure are broken by a pure
 *      function of (seed, a fixed per-slot value, question id) — the same
 *      seed against the same data always explores candidates in the same
 *      order and therefore always finds the same assignment.
 *
 * None of the above changed. What changed is *which slot search() decides to
 * fill next* (previously always the next slot in blueprint-definition order;
 * now the remaining slot with the fewest currently-viable candidates — MRV /
 * fail-first), plus a cheap, safe forward-check before committing to a
 * candidate, plus a hard node/time budget that turns "search never returns"
 * into a normal, quick BankGapException. Reordering which slot is filled
 * when does not change constraint 6 (assigned marks sum to the same total
 * regardless of fill order — sum is commutative) and does not change
 * constraint 8's determinism (still a pure function of seed + data), though
 * for a blueprint with more than one valid assignment it can change *which*
 * valid assignment a given seed lands on, compared to before this fix — see
 * the fix report for why no existing behaviour actually depends on that.
 */
class DeterministicAssemblyService
{
    /**
     * Primary, deterministic search guard — the same input always exhausts
     * the same budget at the same point. Sized well above what MRV +
     * forward-checking need for the pathological shape this fix was built
     * for (tens of nodes in practice — see the fix report's measured
     * runtime), while still bounding worst-case wall time to a few seconds.
     */
    private const DEFAULT_MAX_SEARCH_NODES = 200_000;

    /**
     * Secondary safety net only — protects against an unexpectedly slow
     * per-node cost (e.g. a very large approved pool) that the node count
     * alone might not bound tightly enough. Checked every SEARCH_TIME_CHECK_INTERVAL
     * nodes, never on every node, so it never dominates the node budget's
     * own cost.
     */
    private const DEFAULT_MAX_SEARCH_SECONDS = 5.0;

    private const SEARCH_TIME_CHECK_INTERVAL = 2048;

    public function __construct(
        private readonly BlueprintInspector $inspector,
        private readonly int $maxSearchNodes = self::DEFAULT_MAX_SEARCH_NODES,
        private readonly float $maxSearchSeconds = self::DEFAULT_MAX_SEARCH_SECONDS,
    ) {}

    public function assemble(Assessment $assessment, User $actor, array $options): array
    {
        $assessment->load('blueprint.rows.topic', 'blueprint.typeCounts');
        $reasons = $this->inspector->reasons($assessment);
        if ($assessment->isGraded() && $reasons !== []) {
            throw new BankGapException(['reason' => 'incomplete_blueprint', 'requirements' => $reasons]);
        }

        $scope = AssessmentDeliveryScope::firstOrCreate([
            'assessment_id' => $assessment->id,
            'audience_key' => $options['audience_key'],
        ]);
        $formCount = (int) $options['form_count'];
        $seed = (int) $options['seed'];

        $existing = AssessmentForm::query()
            ->where('assessment_id', $assessment->id)
            ->where('delivery_scope_id', $scope->id)
            ->whereIn('seed', collect(range(0, $formCount - 1))->map(fn ($index) => $seed * 1000 + $index))
            ->with(['deliveryScope', 'formQuestions'])
            ->orderBy('form_index')
            ->orderBy('version')
            ->get();
        $blueprintUpdatedAt = $assessment->blueprint?->updated_at;
        $formsLockedByAttempts = $existing->isNotEmpty()
            && Attempt::query()->whereIn('form_id', $existing->pluck('id'))->exists();
        if ($existing->count() === $formCount && $existing->every(
            fn ($form) => $form->formQuestions->isNotEmpty()
                && (! $blueprintUpdatedAt || $form->created_at->greaterThanOrEqualTo($blueprintUpdatedAt) || $formsLockedByAttempts)
        )) {
            return ['forms' => $existing, 'checks' => $this->checks($existing), 'created' => 0, 'repeatable' => true];
        }
        if ($formsLockedByAttempts) {
            throw new BankGapException([
                'reason' => 'forms_in_use',
                'message' => 'Assembled forms already have student attempts and cannot be regenerated.',
            ]);
        }

        $run = AssemblyRun::create([
            'assessment_id' => $assessment->id,
            'delivery_scope_id' => $scope->id,
            'started_by' => $actor->id,
            'seed' => $seed,
            'requested_forms' => $formCount,
            'status' => 'running',
        ]);

        try {
            $result = DB::transaction(function () use ($assessment, $scope, $formCount, $seed, $options, $existing) {
                if ($existing->isNotEmpty()) {
                    AssessmentForm::query()->whereKey($existing->pluck('id'))->delete();
                }
                // A question missing any of these cannot fill a slot, and the
                // assembly below reads all three as enums — so one approved row
                // with a null type stopped the whole run with "Attempt to read
                // property value on null" rather than being passed over.
                // difficulty and topic_id were already excluded here; type was
                // not.
                $questionsQuery = Question::query()
                    ->where('status', QuestionStatus::APPROVED->value)
                    ->whereNotNull('type')
                    ->whereNotNull('difficulty')
                    ->whereNotNull('topic_id');

                // Group-scoped question reuse exclusion: when an assessment is
                // assigned to one or more groups, exclude any question that has
                // already been used in ANY previous assessment belonging to the
                // same group(s). The current assessment itself is ignored so
                // re-assembly does not lock out its own questions.
                $assignedGroupIds = $assessment->groups()->pluck('groups.id');
                if ($assignedGroupIds->isNotEmpty()) {
                    $usedQuestionIds = AssessmentFormQuestion::query()
                        ->whereHas('form', function ($formQuery) use ($assessment, $assignedGroupIds) {
                            $formQuery->where('assessment_id', '!=', $assessment->id)
                                ->whereHas('assessment.groups', function ($groupQuery) use ($assignedGroupIds) {
                                    $groupQuery->whereIn('groups.id', $assignedGroupIds);
                                });
                        })
                        ->distinct()
                        ->pluck('question_id');

                    if ($usedQuestionIds->isNotEmpty()) {
                        $questionsQuery->whereNotIn('id', $usedQuestionIds);
                    }
                }

                $questions = $questionsQuery->get();
                $exposure = ItemExposure::query()
                    ->where('delivery_scope_id', $scope->id)
                    ->selectRaw('question_id, count(*) as aggregate')
                    ->groupBy('question_id')
                    ->pluck('aggregate', 'question_id');

                $forms = collect();
                for ($index = 0; $index < $formCount; $index++) {
                    $formSeed = $seed * 1000 + $index;
                    // Each element is ['question' => Question, 'assigned_mark' => ?float]
                    // — see selectQuestions()'s docblock for why a plain
                    // Question collection is no longer enough.
                    $selected = $this->selectQuestions($assessment, $questions, $exposure, $formSeed);
                    // Per-student randomization redesign: item/option order
                    // is no longer shuffled here at assembly time — this is
                    // now always the form's CANONICAL/base order (selection
                    // order), which Form Assembly's own preview and marks
                    // review continue to read. randomize_item_order/
                    // randomize_option_order still exist on the assessment,
                    // but now only affect AttemptLifecycleService::snapshotItems()
                    // — a fresh, independent shuffle per STUDENT attempt,
                    // frozen into attempts.item_order_snapshot. See that
                    // class for the actual randomization.
                    $ordered = $selected->values();

                    $form = AssessmentForm::create([
                        'assessment_id' => $assessment->id,
                        'delivery_scope_id' => $scope->id,
                        'form_index' => $index + 1,
                        'version' => chr(65 + $index),
                        'deterministic_seed' => (string) $formSeed,
                        'seed' => $formSeed,
                        'status' => 'ready',
                    ]);

                    foreach ($ordered as $position => $pair) {
                        $question = $pair['question'];
                        $optionValues = $question->optionValues();
                        // Always null at assembly time now — see the
                        // comment above $ordered. AttemptLifecycleService::
                        // shuffleOptionOrder() is the only writer of a
                        // non-null option order from here on, and it writes
                        // to the per-attempt snapshot, never back to this row.
                        $optionOrder = null;
                        // Marks-architecture fix: prefer the blueprint's own
                        // AI-allocated mark for the slot this question filled
                        // (assigned_mark, resolved in selectQuestions() below)
                        // — never the question's own default_points/mark
                        // when an allocation exists. Falls back to today's
                        // exact behaviour when the blueprint has no
                        // allocation array for this difficulty (legacy
                        // blueprints, or the allocator was unreachable at
                        // save time).
                        $resolvedMark = $pair['assigned_mark'] ?? (float) ($question->default_points ?? $question->mark);
                        $form->formQuestions()->create([
                            'question_id' => $question->id,
                            'position' => $position + 1,
                            'option_order' => $optionOrder,
                            'question_snapshot' => [
                                'version_at' => $question->updated_at?->toISOString(),
                                'content' => $question->content,
                                'prompt' => $question->content,
                                'type' => $question->type->value,
                                'status' => $question->status->value,
                                'topic_id' => $question->topic_id,
                                'difficulty' => $question->difficulty->value,
                                'marks' => $resolvedMark,
                                'options' => $optionValues,
                                'answer_key' => Question::normalizeAnswerKey($question->correct_answer),
                                'explanation' => $question->explanation,
                            ],
                            'points' => $resolvedMark,
                        ]);
                        ItemExposure::create([
                            'delivery_scope_id' => $scope->id,
                            'question_id' => $question->id,
                            'form_id' => $form->id,
                            'exposed_at' => now(),
                        ]);
                        $exposure[$question->id] = (int) ($exposure[$question->id] ?? 0) + 1;
                    }
                    $forms->push($form->load(['deliveryScope', 'formQuestions']));
                }

                return ['forms' => $forms, 'checks' => $this->checks($forms), 'created' => $forms->count(), 'repeatable' => true];
            });
            $run->update(['status' => 'completed']);

            return $result;
        } catch (BankGapException $exception) {
            // Already covers the new search_budget_exhausted reason too —
            // search()/selectQuestions() throw the exact same exception type
            // as every other blocker, so this catch, the transaction
            // rollback it happens inside (no partial forms/exposure ever
            // persist), and the assembly_run status update all apply
            // unchanged, with zero code added here.
            $run->update(['status' => 'failed', 'failure_details' => $exception->details]);
            throw $exception;
        }
    }

    /**
     * @return Collection<int, array{question: Question, assigned_mark: ?float}>
     */
    private function selectQuestions(Assessment $assessment, Collection $questions, Collection $exposure, int $seed): Collection
    {
        $blueprint = $assessment->blueprint;
        $slots = collect();
        // Marks-architecture fix: one cursor per difficulty, shared across
        // EVERY row — the AI allocation arrays live on the blueprint itself
        // (Option C), not per topic row, so a slot's position in the array
        // is its position across the whole blueprint's slot-building order,
        // not its position within one row. The row/difficulty iteration
        // order itself is completely unchanged from before this fix.
        $markCursors = ['easy' => 0, 'medium' => 0, 'hard' => 0];
        $markAllocations = [
            'easy' => $blueprint->easy_mark_allocations,
            'medium' => $blueprint->medium_mark_allocations,
            'hard' => $blueprint->hard_mark_allocations,
        ];
        foreach ($blueprint->rows as $row) {
            foreach (['easy', 'medium', 'hard'] as $difficulty) {
                for ($count = 0; $count < $row->{$difficulty.'_count'}; $count++) {
                    $allocationArray = $markAllocations[$difficulty];
                    $cursor = $markCursors[$difficulty]++;
                    // Present only when the blueprint actually has an
                    // allocation for this difficulty AND this slot's
                    // position is within it — anything else (null array,
                    // short array) safely falls back per-slot in search()/
                    // the write site below, exactly as if no allocation had
                    // ever been computed for that slot.
                    $assignedMark = is_array($allocationArray) && array_key_exists($cursor, $allocationArray)
                        ? (float) $allocationArray[$cursor]
                        : null;
                    $slots->push([
                        'topic_id' => $row->topic_id,
                        'topic' => $row->topic->name,
                        'difficulty' => $difficulty,
                        'assigned_mark' => $assignedMark,
                    ]);
                }
            }
        }
        $quotas = $blueprint->typeCounts
            ->mapWithKeys(fn ($row) => [$row->question_type->value => (int) $row->item_count])
            ->all();

        // Unchanged: the two cheap, independent preflight checks. Still run
        // once upfront exactly as before — they catch the simple, common
        // gaps for free before any search starts. What they do NOT catch —
        // a topic that is individually short on some (difficulty, type)
        // combination even though both of these independent totals pass —
        // is precisely the shape search() below now has to actually explore,
        // safely and boundedly, rather than being expected to rule out here.
        foreach ($slots->groupBy(fn ($slot) => $slot['topic_id'].'|'.$slot['difficulty']) as $cellSlots) {
            $slot = $cellSlots->first();
            $available = $questions->where('topic_id', $slot['topic_id'])->filter(fn ($q) => $q->difficulty->value === $slot['difficulty'])->count();
            if ($available < $cellSlots->count()) {
                throw new BankGapException(['topic' => $slot['topic'], 'difficulty' => $slot['difficulty'], 'type' => 'any', 'missing' => $cellSlots->count() - $available]);
            }
        }
        foreach ($quotas as $type => $required) {
            $usable = 0;
            foreach ($slots->groupBy(fn ($slot) => $slot['topic_id'].'|'.$slot['difficulty']) as $cellSlots) {
                $slot = $cellSlots->first();
                $matching = $questions
                    ->where('topic_id', $slot['topic_id'])
                    ->filter(fn ($q) => $q->difficulty->value === $slot['difficulty'] && $q->type->value === $type)
                    ->count();
                $usable += min($matching, $cellSlots->count());
            }
            if ($usable < $required) {
                throw new BankGapException(['topic' => 'any', 'difficulty' => 'any', 'type' => $type, 'missing' => $required - $usable]);
            }
        }

        // Index the approved pool once by (topic, difficulty, type) so every
        // MRV/forward-check/candidate lookup inside search() below is an
        // O(1) array access instead of repeatedly re-filtering the full
        // pool — this is what makes the extra bookkeeping those add
        // affordable per node.
        $pool = [];
        foreach ($questions as $question) {
            $pool[$question->topic_id][$question->difficulty->value][$question->type->value][] = $question;
        }

        $slotList = $slots->all();
        $remaining = array_keys($slotList);
        $nodeCount = 0;
        $deadline = microtime(true) + $this->maxSearchSeconds;
        $selected = $this->search($slotList, $pool, $quotas, [], $remaining, 0.0, (float) $blueprint->total_marks, $exposure, $seed, $deadline, $nodeCount);
        if ($selected === null) {
            $slot = $slots->first();
            $neededType = array_key_first(array_filter($quotas));
            throw new BankGapException(['topic' => $slot['topic'] ?? 'any', 'difficulty' => $slot['difficulty'] ?? 'any', 'type' => $neededType ?? 'any', 'missing' => 1]);
        }

        // $selected is keyed by slot index (search() below fills slots in
        // MRV order, not blueprint order), so restore blueprint order before
        // pairing each chosen question back up with ITS OWN slot's
        // assigned_mark — this keeps the non-randomized item order
        // (randomize_item_order=false) identical to blueprint-definition
        // order, exactly as before this fix.
        ksort($selected);

        return collect($selected)->map(fn ($question, $index) => [
            'question' => $question,
            'assigned_mark' => $slotList[$index]['assigned_mark'],
        ]);
    }

    /**
     * MRV (minimum-remaining-values) backtracking with forward-checking and
     * a hard node/time budget — see this class's own docblock for the full
     * list of constraints this preserves unchanged, and the Form-Assembly-
     * hang fix report for why the previous fixed left-to-right slot order
     * could explode combinatorially on a feasible-but-tightly-constrained
     * blueprint.
     *
     * At each call: picks whichever REMAINING slot currently has the fewest
     * viable candidates (ties broken by lowest original slot index, so the
     * choice is fully deterministic) and branches on that slot's candidates
     * first — a scarce, tightly-constrained requirement gets resolved
     * immediately instead of discovered many levels deep, after a much
     * larger, mostly-interchangeable pool has already been explored.
     *
     * @param  array<int, array{topic_id: string, topic: string, difficulty: string, assigned_mark: ?float}>  $slots  every slot, indexed 0..n-1 (immutable for the whole search)
     * @param  array<string, array<string, array<string, list<Question>>>>  $pool  [topic_id][difficulty][type] => candidates (immutable for the whole search)
     * @param  array<string, int>  $quotas  remaining type quota at this node
     * @param  array<int, Question>  $selected  slot index => chosen Question, for slots already filled on this branch
     * @param  list<int>  $remaining  slot indices not yet filled, on this branch
     * @return array<int, Question>|null  slot index => Question on success, null if no assignment exists from here
     */
    private function search(
        array $slots,
        array $pool,
        array $quotas,
        array $selected,
        array $remaining,
        float $marks,
        float $targetMarks,
        Collection $exposure,
        int $seed,
        float $deadline,
        int &$nodeCount,
    ): ?array {
        // Hard safety budget — required regardless of how well MRV/forward-
        // checking perform on any given blueprint. Node count is the
        // primary, deterministic guard (same input always exhausts it at
        // the same point); the wall-clock deadline is only a secondary
        // backstop, checked infrequently so it never dominates cost.
        $nodeCount++;
        if ($nodeCount > $this->maxSearchNodes
            || ($nodeCount % self::SEARCH_TIME_CHECK_INTERVAL === 0 && microtime(true) > $deadline)
        ) {
            throw new BankGapException([
                'reason' => 'search_budget_exhausted',
                'message' => 'Assembly could not find a valid combination within the search budget.',
                'nodes_explored' => $nodeCount,
                'budget' => $this->maxSearchNodes,
            ]);
        }

        if ($remaining === []) {
            return abs($marks - $targetMarks) < 0.001 && array_sum($quotas) === 0 ? $selected : null;
        }
        if ($marks > $targetMarks) {
            return null;
        }

        // MRV: scan the remaining slots for the one with the fewest viable
        // candidates right now. Generic — this only ever looks at counts,
        // never at a specific topic/difficulty/type value.
        $chosenPos = null;
        $candidates = null;
        foreach ($remaining as $pos => $slotIndex) {
            $slotCandidates = $this->candidatesFor($pool, $slots[$slotIndex], $quotas, $selected);
            if ($candidates === null || count($slotCandidates) < count($candidates)) {
                $chosenPos = $pos;
                $candidates = $slotCandidates;
                if (count($candidates) <= 1) {
                    break; // nothing can be more constrained than 0 or 1 viable candidates
                }
            }
        }

        if ($candidates === []) {
            return null; // this remaining slot has zero viable candidates right now — dead branch
        }

        $slotIndex = $remaining[$chosenPos];
        $slot = $slots[$slotIndex];
        $nextRemaining = $remaining;
        unset($nextRemaining[$chosenPos]);
        $nextRemaining = array_values($nextRemaining);

        // Marks-architecture fix (unchanged): when this slot carries an
        // AI-allocated mark, every candidate contributes that FIXED amount,
        // regardless of which specific approved question fills it.
        $slotMark = $slot['assigned_mark'] ?? null;

        $sorted = collect($candidates)->sortBy(
            // Uses the slot's own fixed index (not recursion depth, which
            // now varies with MRV order) so the tie-break stays a pure,
            // stable function of (seed, this specific slot, question id) —
            // determinism preserved exactly as before.
            fn ($question) => sprintf('%08d-%010u', (int) ($exposure[$question->id] ?? 0), $this->hash($seed + $slotIndex, $question->id))
        );

        foreach ($sorted as $question) {
            $nextQuotas = $quotas;
            $nextQuotas[$question->type->value]--;
            $nextSelected = $selected;
            $nextSelected[$slotIndex] = $question;

            // Forward-check: a cheap, NECESSARY-only feasibility check on
            // every other remaining slot/type — never rejects a state that
            // is genuinely still solvable, only ever prunes a branch that is
            // already provably dead, so it can never cause a false failure
            // for a feasible blueprint like this one.
            if (! $this->remainsFeasible($pool, $slots, $nextRemaining, $nextQuotas, $nextSelected)) {
                continue;
            }

            $contribution = $slotMark ?? (float) $question->default_points;
            $result = $this->search(
                $slots, $pool, $nextQuotas, $nextSelected, $nextRemaining,
                $marks + $contribution, $targetMarks, $exposure, $seed, $deadline, $nodeCount,
            );
            if ($result !== null) {
                return $result;
            }
        }

        return null;
    }

    /**
     * Every not-yet-selected approved question compatible with this slot
     * right now: same topic and difficulty as the slot, and a canonical type
     * the remaining quota still allows.
     *
     * @param  array<string, array<string, array<string, list<Question>>>>  $pool
     * @param  array{topic_id: string, difficulty: string}  $slot
     * @param  array<string, int>  $quotas
     * @param  array<int, Question>  $selected
     * @return list<Question>
     */
    private function candidatesFor(array $pool, array $slot, array $quotas, array $selected): array
    {
        $selectedIds = [];
        foreach ($selected as $question) {
            $selectedIds[$question->id] = true;
        }

        $candidates = [];
        foreach (($pool[$slot['topic_id']][$slot['difficulty']] ?? []) as $type => $typeQuestions) {
            if (($quotas[$type] ?? 0) <= 0) {
                continue;
            }
            foreach ($typeQuestions as $question) {
                if (! isset($selectedIds[$question->id])) {
                    $candidates[] = $question;
                }
            }
        }

        return $candidates;
    }

    /**
     * Necessary-only feasibility check on the remaining, not-yet-filled
     * slots: re-derives the same two independent checks selectQuestions()
     * already runs once upfront (topic×difficulty slot-group coverage,
     * per-type coverage) — but incrementally, after each tentative pick, so
     * a branch that dooms a later requirement is abandoned immediately
     * instead of many levels deeper.
     *
     * Passing this check is never a guarantee a full assignment exists from
     * here (only search() itself proves that) — it only ever guarantees the
     * opposite: failing it means no assignment can possibly exist from here.
     * That asymmetry is exactly what makes pruning on a `false` result safe,
     * and is why this never rejects a genuinely feasible state.
     *
     * @param  array<string, array<string, array<string, list<Question>>>>  $pool
     * @param  array<int, array{topic_id: string, difficulty: string}>  $slots
     * @param  list<int>  $remaining
     * @param  array<string, int>  $quotas
     * @param  array<int, Question>  $selected
     */
    private function remainsFeasible(array $pool, array $slots, array $remaining, array $quotas, array $selected): bool
    {
        $selectedIds = [];
        foreach ($selected as $question) {
            $selectedIds[$question->id] = true;
        }

        $groupNeeds = [];
        foreach ($remaining as $slotIndex) {
            $slot = $slots[$slotIndex];
            $key = $slot['topic_id'].'|'.$slot['difficulty'];
            $groupNeeds[$key] = ($groupNeeds[$key] ?? 0) + 1;
        }

        // Per remaining (topic, difficulty) group: enough remaining
        // candidates of ANY still-open type to fill every slot in that group.
        foreach ($groupNeeds as $key => $needed) {
            [$topicId, $difficulty] = explode('|', $key, 2);
            $available = 0;
            foreach (($pool[$topicId][$difficulty] ?? []) as $type => $typeQuestions) {
                if (($quotas[$type] ?? 0) <= 0) {
                    continue;
                }
                foreach ($typeQuestions as $question) {
                    if (! isset($selectedIds[$question->id])) {
                        $available++;
                    }
                }
            }
            if ($available < $needed) {
                return false;
            }
        }

        // Per remaining type: enough remaining candidates across ANY
        // remaining (topic, difficulty) group to satisfy that type's quota.
        $remainingGroups = array_keys($groupNeeds);
        foreach ($quotas as $type => $needed) {
            if ($needed <= 0) {
                continue;
            }
            $available = 0;
            foreach ($remainingGroups as $key) {
                [$topicId, $difficulty] = explode('|', $key, 2);
                foreach (($pool[$topicId][$difficulty][$type] ?? []) as $question) {
                    if (! isset($selectedIds[$question->id])) {
                        $available++;
                    }
                }
            }
            if ($available < $needed) {
                return false;
            }
        }

        return true;
    }

    private function hash(int $seed, string $value): int
    {
        return (int) sprintf('%u', crc32($seed.'|'.$value));
    }

    private function checks(Collection $forms): array
    {
        return [
            'same_total_marks' => $forms->pluck('formQuestions')->map(fn ($items) => (float) $items->sum('points'))->unique()->count() === 1,
            'same_item_count' => $forms->map(fn ($form) => $form->formQuestions->count())->unique()->count() === 1,
            'approved_only' => $forms->every(fn ($form) => $form->formQuestions->every(
                fn ($item) => ($item->question_snapshot['status'] ?? null) === QuestionStatus::APPROVED->value
            )),
        ];
    }
}
