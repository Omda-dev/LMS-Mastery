<?php

namespace App\Http\Resources;

use App\Services\Assessment\BlueprintInspector;
use Illuminate\Http\Resources\Json\JsonResource;

class BlueprintResource extends JsonResource
{
    public function toArray($request): array
    {
        $assessment = $this->assessment;
        $inspector = app(BlueprintInspector::class);

        return [
            'assessment_id' => $assessment->id,
            'assessment_title' => $assessment->title,
            'assessment_type' => $assessment->type->value,
            'total_marks' => (float) $this->total_marks,
            'complete' => $inspector->complete($assessment),
            'incomplete_reasons' => $inspector->reasons($assessment),
            'rows' => $this->rows->map(fn ($row) => [
                'topic_id' => $row->topic_id,
                'topic_name' => $row->topic?->name,
                'easy_count' => $row->easy_count,
                'medium_count' => $row->medium_count,
                'hard_count' => $row->hard_count,
                'session_ids' => $row->session_ids ?? [],
            ]),
            'type_counts' => $this->typeCounts->map(fn ($row) => [
                'question_type' => $row->question_type->value,
                'item_count' => $row->item_count,
            ]),
            // Marks-architecture fix: informational only — instructors can
            // see what the AI proposed for this assessment's own blueprint.
            // Null when never computed (legacy blueprint, or the allocator
            // was unreachable at save time) — assembly still works, using
            // each question's own default marks instead (see
            // DeterministicAssemblyService).
            'mark_allocation' => [
                'easy' => $this->easy_mark_allocations,
                'medium' => $this->medium_mark_allocations,
                'hard' => $this->hard_mark_allocations,
            ],
        ];
    }
}
