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
            // Phase O-1: raw boundaries for display, plus a backend-derived
            // status/boolean so the frontend never re-implements the temporal
            // comparison itself. Pure availability window only — does not
            // fold in publish status, Assigned Groups (G-1), or attempt limit,
            // which are already enforced independently before an assessment
            // ever reaches this resource / before a new attempt is created.
            'available_from' => $this->available_from?->toISOString(),
            'last_allowed_start' => $this->last_allowed_start?->toISOString(),
            'availability_status' => $this->availabilityStatus(),
            'can_start_new_attempt' => $this->canStartNewAttemptAt(),
            // Present when the caller (index()/show()) attached it; null
            // otherwise. Lets the frontend keep "Resume" available even when
            // availability_status is 'closed' or 'upcoming'.
            'active_attempt_id' => $this->active_attempt_id ?? null,
            'max_attempts' => $this->max_attempts ?? $this->attempt_limit,
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
