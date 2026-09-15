<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class DailyPlanResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'student_id' => $this->student_id,
            'date' => $this->plan_date?->toDateString(),
            'plan_date' => $this->plan_date?->toDateString(),
            'capacity_minutes' => (int) $this->capacity_minutes,
            'planned_minutes' => (int) $this->total_minutes,
            'total_minutes' => (int) $this->total_minutes,
            'status' => $this->status,
            'items' => DailyPlanItemResource::collection($this->whenLoaded('items')),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
