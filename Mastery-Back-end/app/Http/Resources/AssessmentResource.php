<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class AssessmentResource extends JsonResource
{
    public function toArray($request): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'type' => $this->type?->value ?? $this->type,
            'is_graded' => $this->is_graded,
            'status' => $this->status?->value ?? $this->status,
            'duration_minutes' => $this->duration_minutes,
            'due_at' => $this->due_at?->toISOString(),
            'max_attempts' => $this->max_attempts ?? $this->attempt_limit,
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
