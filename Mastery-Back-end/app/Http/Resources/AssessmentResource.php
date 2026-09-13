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
            'attempt_limit' => $this->attempt_limit ?? $this->max_attempts,

            // Student-assessment UX fix: derived server-side, from the exact
            // same unfiltered per-student attempt count
            // AttemptLifecycleService::startOrResume() enforces against —
            // never a client-side guess. `attempts_used`/`attempts_remaining`
            // are null (not 0) when the caller never attached the
            // `attempts_used` attribute at all, so the frontend can tell
            // "genuinely zero attempts" apart from "this endpoint didn't
            // compute it" instead of assuming an assessment is untouched.
            'attempts_used' => $this->attempts_used ?? null,
            'attempts_remaining' => $this->attempts_used !== null
                ? max(0, $this->resolvedAttemptLimit() - (int) $this->attempts_used)
                : null,
            'attempt_limit_reached' => $this->attempts_used !== null
                && (int) $this->attempts_used >= $this->resolvedAttemptLimit(),
            'has_released_result' => (bool) ($this->has_released_result ?? false),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }

    /**
     * Mirrors AttemptLifecycleService::startOrResume()'s own
     * `max(1, (int) ($assessment->attempt_limit ?? $assessment->max_attempts ?? 1))`
     * exactly, so a display value here can never disagree with what actual
     * enforcement uses. Display-only: this resource never gates a start —
     * that stays exclusively AttemptLifecycleService's job.
     */
    private function resolvedAttemptLimit(): int
    {
        return max(1, (int) ($this->attempt_limit ?? $this->max_attempts ?? 1));
    }
}
