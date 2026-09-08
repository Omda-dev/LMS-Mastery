<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class QuestionResource extends JsonResource
{
    public function toArray($request): array
    {
        return [
            'id' => $this->id,
            'text' => $this->content,
            'type' => $this->type?->value,
            'topic_id' => $this->topic_id,
            'topic' => $this->whenLoaded('topic', fn () => [
                'id' => $this->topic?->id,
                'name' => $this->topic?->name,
            ]),
            'difficulty' => $this->difficulty?->value,
            'marks' => (float) $this->default_points,
            'language' => $this->language,
            'source' => $this->source?->value,
            'generation_brief' => $this->generation_brief,
            'explanation' => $this->explanation,
            'answer' => array_merge(
                $this->correct_answer ?? [],
                $this->options === null ? [] : ['options' => $this->options],
            ),
            'status' => $this->status?->value,
            'creator' => $this->whenLoaded('creator', fn () => [
                'id' => $this->creator?->id,
                'name' => $this->creator?->name,
                'email' => $this->creator?->email,
            ]),
            'reviewer' => $this->whenLoaded('reviewer', fn () => $this->reviewer ? [
                'id' => $this->reviewer->id,
                'name' => $this->reviewer->name,
                'email' => $this->reviewer->email,
            ] : null),
            'reviewed_at' => $this->reviewed_at?->toISOString(),
            'rejection_reason' => $this->rejection_reason,
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
