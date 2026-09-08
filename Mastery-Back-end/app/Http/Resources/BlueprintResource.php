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
                'weight_percentage' => (float) $row->weight_percentage,
                'easy_count' => $row->easy_count,
                'medium_count' => $row->medium_count,
                'hard_count' => $row->hard_count,
                'session_ids' => $row->session_ids ?? [],
            ]),
            'type_counts' => $this->typeCounts->map(fn ($row) => [
                'question_type' => $row->question_type->value,
                'item_count' => $row->item_count,
            ]),
        ];
    }
}
