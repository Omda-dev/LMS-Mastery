<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AssessmentFormResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $items = $this->relationLoaded('formQuestions')
            ? $this->formQuestions->map(fn ($item): array => [
                'id' => $item->id,
                'question_id' => $item->question_id,
                'position' => $item->position,
                'points' => (float) $item->points,
                'option_order' => $item->option_order,
            ])->values()
            : FormItemResource::collection($this->whenLoaded('items'));

        $itemCount = $this->relationLoaded('formQuestions')
            ? $this->formQuestions->count()
            : ($this->relationLoaded('items') ? $this->items->count() : 0);
        $totalMarks = $this->relationLoaded('formQuestions')
            ? (float) $this->formQuestions->sum('points')
            : null;

        return [
            'id' => $this->id,
            'assessment_id' => $this->assessment_id,
            'form_index' => $this->form_index,
            'version' => $this->version,
            'deterministic_seed' => $this->deterministic_seed,
            'seed' => $this->seed ?? $this->deterministic_seed,
            'status' => $this->status ?? 'generated',
            'audience_key' => $this->whenLoaded('deliveryScope', fn () => $this->deliveryScope?->audience_key),
            'item_count' => $itemCount,
            'total_marks' => $totalMarks,
            'items' => $items,
        ];
    }
}
