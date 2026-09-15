<?php

namespace App\Http\Resources;

use App\Enums\QuestionType;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;

class AssessmentFormResource extends JsonResource
{
    /**
     * Read-only Form Assembly preview. Every preview field is derived from the
     * FROZEN `assessment_form_questions.question_snapshot` (what was actually
     * assembled into the form) — never rebuilt from the live `questions` table.
     * The only live look-ups are display metadata that cannot change after
     * creation: the topic's name and the question's `source`.
     *
     * Answer-key / explanation / model-answer preview is gated on the `assemble`
     * ability (Academic Administrator) — the role that owns Form Assembly.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $user = $request->user();
        $canPreviewAnswers = $user
            && $this->assessment
            && $user->can('assemble', $this->assessment);

        if ($this->relationLoaded('formQuestions')) {
            $topicNames = $this->formQuestions
                ->mapWithKeys(fn ($fq) => [
                    (string) ($fq->question_snapshot['topic_id'] ?? $fq->question_id) => $fq->question?->topic?->name,
                ])
                ->filter()
                ->all();

            $items = $this->formQuestions
                ->sortBy('position')
                ->values()
                ->map(fn ($fq) => $this->previewItem($fq, $topicNames, $canPreviewAnswers))
                ->all();

            $snapshots = $this->formQuestions
                ->map(fn ($fq) => is_array($fq->question_snapshot) ? $fq->question_snapshot : []);

            $distribution = $this->buildDistribution($snapshots, $topicNames);
            $itemCount = $this->formQuestions->count();
            $totalMarks = (float) $this->formQuestions->sum('points');
        } else {
            $items = FormItemResource::collection($this->whenLoaded('items'));
            $itemCount = $this->relationLoaded('items') ? $this->items->count() : 0;
            $totalMarks = null;
            $distribution = null;
        }

        return [
            'id' => $this->id,
            'assessment_id' => $this->assessment_id,
            'form_index' => $this->form_index,
            'version' => $this->version,
            'deterministic_seed' => $this->deterministic_seed,
            'seed' => $this->seed ?? $this->deterministic_seed,
            'status' => $this->status ?? 'generated',
            'audience_key' => $this->whenLoaded('deliveryScope', fn () => $this->deliveryScope?->audience_key),
            // Group-specific exam versions redesign: which assigned group (if
            // any) this form is mapped to — read-only display; the
            // assessment_group_forms table itself stays the sole source of
            // truth for student form resolution.
            'assigned_group' => $this->whenLoaded('groupAssignment', fn () => $this->groupAssignment?->group ? [
                'id' => $this->groupAssignment->group->id,
                'name' => $this->groupAssignment->group->name,
            ] : null),
            'item_count' => $itemCount,
            'total_marks' => $totalMarks,
            'distribution' => $distribution,
            'items' => $items,
            // Manual marks-override feature: true once any Attempt
            // references this form (in progress or submitted) — the exact
            // same condition AssessmentAssemblyController::updateMarks()
            // enforces server-side as its authoritative guard. This field
            // only lets the frontend pre-emptively hide "Edit marks"; it is
            // never itself trusted for the actual mutation. Populated via
            // withCount('attempts')/loadCount('attempts') at every call
            // site to avoid N+1 — defaults to false (never null) if a
            // caller ever forgets to load it.
            'locked_by_attempts' => (int) ($this->attempts_count ?? 0) > 0,
        ];
    }

    /**
     * @param  array<string, ?string>  $topicNames
     * @return array<string, mixed>
     */
    private function previewItem($fq, array $topicNames, bool $canPreviewAnswers): array
    {
        $snapshot = is_array($fq->question_snapshot) ? $fq->question_snapshot : [];
        $topicId = $snapshot['topic_id'] ?? null;

        $item = [
            'id' => $fq->id,
            'question_id' => $fq->question_id,
            'position' => $fq->position,
            'points' => (float) $fq->points,
            'type' => $snapshot['type'] ?? $fq->question?->type?->value,
            'difficulty' => $snapshot['difficulty'] ?? null,
            'topic_id' => $topicId,
            'topic_name' => $topicId !== null ? ($topicNames[(string) $topicId] ?? null) : null,
            'content' => $snapshot['content'] ?? $snapshot['prompt'] ?? null,
            'options' => array_values((array) ($snapshot['options'] ?? [])),
            'option_order' => $fq->option_order,
            // `source` is immutable after question creation, so the live value is
            // the frozen value.
            'source' => $fq->question?->source?->value,
            'snapshot_status' => $snapshot['status'] ?? null,
        ];

        if ($canPreviewAnswers) {
            $item['explanation'] = $snapshot['explanation'] ?? null;
            $item['answer_key'] = array_values((array) ($snapshot['answer_key'] ?? []));
            $item['answer'] = $this->reconstructAnswer($snapshot);
        }

        return $item;
    }

    /**
     * Rebuild the structured answer shape the QuestionAnswerKey component expects
     * ({ correct, options } / { model_answer }) from the frozen flat `answer_key`
     * list + frozen `options`. Nothing is read from the live question.
     *
     * @param  array<string, mixed>  $snapshot
     * @return array<string, mixed>|null
     */
    private function reconstructAnswer(array $snapshot): ?array
    {
        $type = $snapshot['type'] ?? null;
        $key = array_values(array_filter(
            (array) ($snapshot['answer_key'] ?? []),
            fn ($value) => $value !== null && $value !== '',
        ));
        $options = array_values((array) ($snapshot['options'] ?? []));

        return match ($type) {
            'true_false' => $key === []
                ? null
                : ['correct' => in_array(strtolower((string) $key[0]), ['true', '1', 't', 'yes', 'y'], true)],

            'multiple_response' => ($key === [] && $options === [])
                ? null
                : array_merge(['correct' => $key], $options === [] ? [] : ['options' => $options]),

            'single_choice', 'numeric' => ($key === [] && $options === [])
                ? null
                : array_merge(['correct' => $key[0] ?? null], $options === [] ? [] : ['options' => $options]),

            // Code answer keys are not captured in the snapshot (normalizeAnswerKey
            // returns [] for {starter_code, rubric}); only what was frozen shows.
            'short_answer', 'open_response', 'code' => $key === []
                ? null
                : ['model_answer' => $key[0]],

            default => ($key === [] && $options === [])
                ? null
                : array_merge(['correct' => $key], $options === [] ? [] : ['options' => $options]),
        };
    }

    /**
     * Additive per-form distribution derived from the frozen snapshots. Not
     * persisted — computed on read.
     *
     * @param  Collection<int, array<string, mixed>>  $snapshots
     * @param  array<string, ?string>  $topicNames
     * @return array<string, mixed>
     */
    private function buildDistribution(Collection $snapshots, array $topicNames): array
    {
        $topics = $snapshots
            ->groupBy(fn ($snapshot) => (string) ($snapshot['topic_id'] ?? ''))
            ->map(fn (Collection $group, string $topicId) => [
                'topic_id' => $topicId === '' ? null : $topicId,
                'topic_name' => $topicNames[$topicId] ?? null,
                'count' => $group->count(),
            ])
            ->values()
            ->all();

        $difficulties = ['easy' => 0, 'medium' => 0, 'hard' => 0];
        $types = array_fill_keys(QuestionType::values(), 0);

        foreach ($snapshots as $snapshot) {
            $difficulty = $snapshot['difficulty'] ?? null;
            if (is_string($difficulty) && array_key_exists($difficulty, $difficulties)) {
                $difficulties[$difficulty]++;
            }

            $type = $snapshot['type'] ?? null;
            if (is_string($type) && array_key_exists($type, $types)) {
                $types[$type]++;
            }
        }

        return [
            'topics' => $topics,
            'difficulties' => $difficulties,
            'types' => $types,
        ];
    }
}
