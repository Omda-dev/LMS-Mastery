<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class DailyPlanItemResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'plan_id' => $this->plan_id,
            'session_id' => $this->session_id,
            'topic_id' => $this->topic_id,
            'module_id' => $this->module_id,
            'scheduled_date' => $this->scheduled_date?->toDateString(),
            'activity_type' => $this->activity_type,
            'title' => $this->title,
            'notes' => $this->notes,
            'description' => $this->notes,
            'priority' => $this->priority,
            'estimated_minutes' => $this->estimated_minutes,
            // 'duration_minutes' => $this->estimated_minutes,
            'status' => $this->status instanceof \BackedEnum ? $this->status->value : $this->status,
            'skip_reason' => $this->skip_reason,
            'shifted_to_date' => $this->shifted_to_date?->toDateString(),
            'is_pinned' => (bool) $this->is_pinned,
            'pinned_by' => $this->pinned_by,
            'pinned_at' => $this->pinned_at?->toISOString(),
            'completed_at' => $this->completed_at?->toISOString(),
            // The practice paper for this item's priority tier, sat in the exam
            // player. A day can carry several tiers and each has its own paper,
            // so this is per item rather than per plan.
            'practice_assessment_id' => $this->practice_assessment_id,
            'session' => CourseSessionResource::make($this->whenLoaded('session')),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
