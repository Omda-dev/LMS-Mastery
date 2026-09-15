<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class StudyAvailabilityResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'student_id' => $this->id,
            'available_minutes_per_day' => (int) ($this->available_minutes_per_day !== null ? $this->available_minutes_per_day : config('daily_plan.default_daily_minutes', 120)),
            'available_minutes' => (int) ($this->available_minutes_per_day !== null ? $this->available_minutes_per_day : config('daily_plan.default_daily_minutes', 120)),
            'available_study_days' => $this->available_study_days ?: [
                'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday',
            ],
        ];
    }
}
