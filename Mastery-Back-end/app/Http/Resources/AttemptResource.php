<?php

namespace App\Http\Resources;

use App\Enums\AttemptState;
use App\Enums\GradingSource;
use App\Enums\RoleEnum;
use App\Models\AuditEvent;
use App\Models\MasteryScore;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;

class AttemptResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $state = $this->state?->value ?? $this->state;
        $released = $this->released_at !== null;
        $canSeeScore = $released || ! $request->user()?->hasRole(RoleEnum::STUDENT->value);
        $totalMarks = $this->totalMarks();
        $evidences = $this->evidences();
        $topicScores = $released ? $this->topicScoreRows($evidences) : [];
        $masteryByTopic = $released ? $this->masteryByTopic(collect($topicScores)->pluck('topic_id')) : collect();
        $evidenceCount = $released ? $this->evidenceCount($evidences) : 0;

        return [
            'id' => $this->id,
            'assessment_id' => $this->assessment_id,
            'form_id' => $this->form_id,
            'assessment_form_id' => $this->assessment_form_id,
            'form_version' => $this->form_version,
            'student_id' => $this->student_id,
            'state' => $state,
            'status' => $state,
            'score' => $this->when($canSeeScore, $this->score),
            'total_marks' => $this->when($canSeeScore && $totalMarks > 0, $totalMarks),
            'percentage' => $this->when(
                $canSeeScore && $totalMarks > 0,
                fn () => round(((float) $this->score / $totalMarks) * 100, 2)
            ),
            'feedback' => $this->when($released, fn () => $this->releasedFeedback()),
            'source' => $this->when($released, fn () => $this->gradingSourceLabel()),
            'evidence_count' => $this->when($released, fn () => $evidenceCount),
            'evidence' => $this->when($released, fn () => $evidenceCount.' record'.($evidenceCount === 1 ? '' : 's')),
            'mastery_change' => $this->when($released, fn () => $this->masteryChangeSummary($topicScores, $masteryByTopic)),
            'topic_scores' => $this->when($released, $topicScores),
            'questions' => $this->when($released && $this->relationLoaded('answers'), fn () => $this->releasedQuestions()),
            'started_at' => $this->started_at?->toISOString(),
            'expires_at' => $this->expires_at?->toISOString(),
            'remaining_seconds' => $this->expires_at
                ? max(0, now()->diffInSeconds($this->expires_at, false))
                : null,
            'submitted_at' => $this->submitted_at?->toISOString(),
            'auto_submitted_at' => $this->auto_submitted_at?->toISOString(),
            'last_saved_at' => $this->last_saved_at?->toISOString(),
            'released_at' => $this->released_at?->toISOString(),
            'attempt_number' => $this->attempt_number,
            'attempt_limit' => $this->assessment?->attempt_limit ?? $this->assessment?->max_attempts,
            'selected_for_result' => $this->selected_for_result,
            // Anti-cheat lock mode V1: server-derived from audit_events, not
            // a stored column — never reset on refresh (no client cache to
            // go stale), never trusted from the client. Only computed for an
            // in-progress attempt: it is the only state where a resuming
            // ExamPlayer needs it to restore its warning UI; every other
            // state (submitted/graded/expired/...) has nothing left to lock.
            'exam_violation_count' => $state === AttemptState::IN_PROGRESS->value
                ? $this->examViolationCount()
                : null,
            'assessment' => $this->whenLoaded('assessment', fn () => [
                'id' => $this->assessment->id,
                'title' => $this->assessment->title,
                'type' => $this->assessment->type?->value ?? $this->assessment->type,
                'duration_minutes' => $this->assessment->duration_minutes,
                'total_marks' => $this->assessment->blueprint?->total_marks ?: $totalMarks,
            ]),
            'items' => is_array($this->item_order_snapshot) && $this->item_order_snapshot !== []
                ? $this->item_order_snapshot
                : $this->whenLoaded('form', fn () => FormItemResource::collection($this->form->items)),
            'answers' => AttemptAnswerResource::collection($this->whenLoaded('answers')),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }

    private function examViolationCount(): int
    {
        return AuditEvent::query()
            ->where('event_type', 'exam_violation')
            ->where('metadata->attempt_id', $this->id)
            ->count();
    }

    private function totalMarks(): float
    {
        $blueprintMarks = (float) ($this->assessment?->blueprint?->total_marks ?? 0);
        if ($blueprintMarks > 0) {
            return $blueprintMarks;
        }

        $snapshot = collect($this->item_order_snapshot ?? []);
        if ($snapshot->isEmpty()) {
            return 0.0;
        }

        return (float) $snapshot->sum(fn ($item) => (float) ($item['points'] ?? $item['marks'] ?? 0));
    }

    private function evidences(): Collection
    {
        if (! $this->relationLoaded('answers')) {
            return collect();
        }

        return $this->answers->flatMap(
            fn ($answer) => $answer->relationLoaded('masteryEvidences') ? $answer->masteryEvidences : []
        );
    }

    private function masteryByTopic(Collection $topicIds): Collection
    {
        $ids = $topicIds->filter()->unique()->values();
        if ($ids->isEmpty() || ! $this->student_id) {
            return collect();
        }

        return MasteryScore::query()
            ->where('student_id', $this->student_id)
            ->whereIn('topic_id', $ids)
            ->get()
            ->keyBy('topic_id');
    }

    private function evidenceCount(Collection $evidences): int
    {
        if ($evidences->isNotEmpty()) {
            return $evidences->count();
        }

        if (! $this->relationLoaded('answers')) {
            return 0;
        }

        return $this->answers
            ->filter(fn ($answer) => $answer->graded_at || $answer->marks_awarded !== null)
            ->count();
    }

    private function topicScoreRows(Collection $evidences): array
    {
        if ($evidences->isNotEmpty()) {
            $masteryByTopic = $this->masteryByTopic($evidences->pluck('topic_id'));

            return $evidences->groupBy('topic_id')->map(function ($items) use ($masteryByTopic): array {
                $topicId = $items->first()?->topic_id;
                $avg = (float) $items->avg('raw_score');
                $current = $topicId ? $masteryByTopic->get($topicId) : null;

                return [
                    'topic_id' => $topicId,
                    'topic_name' => $items->first()?->topic?->name,
                    'name' => $items->first()?->topic?->name,
                    'percentage' => $this->asPercent($avg) ?? 0,
                    'current_mastery' => $this->asPercent($current?->score !== null ? (float) $current->score : null),
                ];
            })->values()->all();
        }

        if (! $this->relationLoaded('answers')) {
            return [];
        }

        $grouped = [];
        foreach ($this->answers as $answer) {
            [$topicId, $topicName] = $this->answerTopic($answer);
            if (! $topicId) {
                continue;
            }
            $max = (float) (
                $answer->assessmentFormQuestion?->points
                ?? data_get($answer->assessmentFormQuestion?->question_snapshot, 'marks')
                ?? $answer->questionVersion?->question?->mark
                ?? 0
            );
            $awarded = (float) ($answer->marks_awarded ?? 0);
            $grouped[$topicId]['name'] = $topicName;
            $grouped[$topicId]['scores'][] = $max > 0 ? ($awarded / $max) * 100 : 0.0;
        }

        $masteryByTopic = $this->masteryByTopic(collect(array_keys($grouped)));

        return collect($grouped)->map(function (array $row, string $topicId) use ($masteryByTopic): array {
            $current = $masteryByTopic->get($topicId);

            return [
                'topic_id' => $topicId,
                'topic_name' => $row['name'],
                'name' => $row['name'],
                'percentage' => round(array_sum($row['scores']) / max(count($row['scores']), 1), 2),
                'current_mastery' => $this->asPercent($current?->score !== null ? (float) $current->score : null),
            ];
        })->values()->all();
    }

    private function answerTopic(mixed $answer): array
    {
        $topic = $answer->questionVersion?->question?->topic
            ?? $answer->assessmentFormQuestion?->question?->topic;
        $topicId = $topic?->id
            ?? $answer->questionVersion?->question?->topic_id
            ?? $answer->assessmentFormQuestion?->question?->topic_id
            ?? data_get($answer->assessmentFormQuestion?->question_snapshot, 'topic_id');
        $topicName = $topic?->name
            ?? data_get($answer->assessmentFormQuestion?->question_snapshot, 'topic')
            ?? 'Topic';

        return [$topicId, $topicName];
    }

    private function asPercent(?float $value): ?float
    {
        if ($value === null) {
            return null;
        }

        $percent = abs($value) <= 1 ? $value * 100 : $value;
        while ($percent > 100) {
            $percent /= 100;
        }

        return round(max(0, $percent), 2);
    }

    private function releasedFeedback(): ?string
    {
        if (! $this->relationLoaded('answers')) {
            return null;
        }

        $text = $this->answers->pluck('feedback')->filter()->values()->implode("\n");

        return $text !== '' ? $text : null;
    }

    private function masteryChangeSummary(array $topicScores, Collection $masteryByTopic): string
    {
        $topicCount = count($topicScores);
        if ($topicCount === 0) {
            return 'No topic evidence yet';
        }

        if ($masteryByTopic->isNotEmpty()) {
            $average = (int) round($masteryByTopic->avg(
                fn ($score) => $this->asPercent((float) $score->score) ?? 0
            ));

            return $topicCount.' topic'.($topicCount === 1 ? '' : 's').' · '.$average.'% mastery';
        }

        $attemptAverage = (int) round(collect($topicScores)->avg('percentage') ?? 0);

        return $topicCount.' topic'.($topicCount === 1 ? '' : 's').' · '.$attemptAverage.'% on this result';
    }

    private function gradingSourceLabel(): string
    {
        if (! $this->relationLoaded('answers')) {
            return 'Released by your instructor';
        }

        $sources = $this->answers
            ->map(fn ($answer) => $answer->grading_source?->value ?? $answer->grading_source)
            ->filter()
            ->unique()
            ->values();

        if ($sources->isEmpty()) {
            return 'Released by your instructor';
        }

        if ($sources->count() > 1) {
            return 'Mixed grading';
        }

        return match ($sources->first()) {
            GradingSource::AUTOMATIC->value => 'Auto-graded',
            GradingSource::AI_PROPOSED_HUMAN_ACCEPTED->value => 'Instructor accepted an AI proposal',
            GradingSource::HUMAN_ADJUSTED->value => 'Instructor adjusted the grade',
            GradingSource::MANUAL->value => 'Graded by your instructor',
            default => 'Released by your instructor',
        };
    }

    private function releasedQuestions(): array
    {
        $snapshot = collect($this->item_order_snapshot ?? [])->keyBy(
            fn ($item) => $item['assessment_form_question_id'] ?? $item['form_item_id'] ?? $item['id'] ?? ''
        );

        return $this->answers->map(function ($answer) use ($snapshot): array {
            $item = $snapshot->get($answer->assessment_form_question_id)
                ?? $snapshot->get($answer->form_item_id)
                ?? [];

            return [
                'id' => $answer->id,
                'prompt' => $item['content'] ?? $item['prompt'] ?? 'Question',
                'marks_awarded' => $answer->marks_awarded,
                'max_marks' => $item['points'] ?? $item['marks'] ?? null,
                'feedback' => $answer->feedback,
                'grading_source' => $answer->grading_source?->value ?? $answer->grading_source,
                'student_answer' => $answer->answer,
            ];
        })->values()->all();
    }
}
