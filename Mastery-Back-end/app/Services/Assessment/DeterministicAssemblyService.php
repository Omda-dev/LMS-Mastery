<?php

namespace App\Services\Assessment;

use App\Enums\QuestionStatus;
use App\Exceptions\BankGapException;
use App\Models\AssemblyRun;
use App\Models\Assessment;
use App\Models\AssessmentDeliveryScope;
use App\Models\AssessmentForm;
use App\Models\Attempt;
use App\Models\ItemExposure;
use App\Models\Question;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class DeterministicAssemblyService
{
    public function __construct(private readonly BlueprintInspector $inspector) {}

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
                $questions = Question::query()
                    ->where('status', QuestionStatus::APPROVED->value)
                    ->whereNotNull('difficulty')
                    ->whereNotNull('topic_id')
                    ->get();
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
                    $ordered = $options['randomize_item_order'] ?? $assessment->randomize_item_order
                        ? $selected->sortBy(fn ($pair) => $this->hash($formSeed + 17, $pair['question']->id))->values()
                        : $selected->values();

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
                        $optionOrder = null;
                        if (($options['randomize_option_order'] ?? $assessment->randomize_option_order) && $optionValues !== []) {
                            $optionOrder = collect(array_keys($optionValues))
                                ->sortBy(fn ($option) => $this->hash($formSeed + 31, $question->id.'|'.$option))
                                ->values()->all();
                        }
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

        foreach ($slots->groupBy(fn ($slot) => $slot['topic_id'].'|'.$slot['difficulty']) as $cellSlots) {
            $slot = $cellSlots->first();
            $available = $questions->where('topic_id', $slot['topic_id'])->filter(fn ($q) => $q->difficulty->value === $slot['difficulty'])->count();
            if ($available < $cellSlots->count()) {
                throw new BankGapException(['topic' => $slot['topic'], 'difficulty' => $slot['difficulty'], 'type' => 'any', 'missing' => $cellSlots->count() - $available]);
            }
        }
        foreach ($quotas as $type => $required) {
            $available = $questions->filter(fn ($q) => $q->type->value === $type)->count();
            if ($available < $required) {
                throw new BankGapException(['topic' => 'any', 'difficulty' => 'any', 'type' => $type, 'missing' => $required - $available]);
            }
        }

        $slotList = $slots->all();
        $selected = $this->search($slotList, $questions, $quotas, [], 0.0, (float) $blueprint->total_marks, $exposure, $seed, 0);
        if ($selected === null) {
            $slot = $slots->first();
            $neededType = array_key_first(array_filter($quotas));
            throw new BankGapException(['topic' => $slot['topic'] ?? 'any', 'difficulty' => $slot['difficulty'] ?? 'any', 'type' => $neededType ?? 'any', 'missing' => 1]);
        }

        // $selected[$n] was built at recursion index $n in exact lockstep
        // with $slotList[$n] (search() below only ever appends one question
        // per index step) — so zipping the two by position recovers each
        // chosen question's assigned_mark without changing search()'s
        // recursion/backtracking logic at all.
        return collect($selected)->map(fn ($question, $index) => [
            'question' => $question,
            'assigned_mark' => $slotList[$index]['assigned_mark'],
        ]);
    }

    private function search(array $slots, Collection $questions, array $quotas, array $selected, float $marks, float $targetMarks, Collection $exposure, int $seed, int $index): ?array
    {
        if ($index === count($slots)) {
            return abs($marks - $targetMarks) < 0.001 && array_sum($quotas) === 0 ? $selected : null;
        }
        if ($marks > $targetMarks) {
            return null;
        }

        $slot = $slots[$index];
        $selectedIds = collect($selected)->pluck('id');
        $candidates = $questions
            ->where('topic_id', $slot['topic_id'])
            ->filter(fn ($question) => $question->difficulty->value === $slot['difficulty'])
            ->filter(fn ($question) => ($quotas[$question->type->value] ?? 0) > 0)
            ->reject(fn ($question) => $selectedIds->contains($question->id))
            ->sortBy(fn ($question) => sprintf('%08d-%010u', (int) ($exposure[$question->id] ?? 0), $this->hash($seed + $index, $question->id)));

        // Marks-architecture fix: when this slot carries an AI-allocated
        // mark, every candidate contributes that FIXED amount to the
        // running total, regardless of which specific approved question
        // fills it — the mark belongs to the slot (this assessment's own
        // allocation), not to the question. Falls back to the question's
        // own default_points, exactly as before, when the slot has none.
        $slotMark = $slot['assigned_mark'] ?? null;

        foreach ($candidates as $question) {
            $nextQuotas = $quotas;
            $nextQuotas[$question->type->value]--;
            $contribution = $slotMark ?? (float) $question->default_points;
            $result = $this->search($slots, $questions, $nextQuotas, [...$selected, $question], $marks + $contribution, $targetMarks, $exposure, $seed, $index + 1);
            if ($result !== null) {
                return $result;
            }
        }

        return null;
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
