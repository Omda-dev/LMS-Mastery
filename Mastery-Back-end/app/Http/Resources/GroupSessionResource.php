<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class GroupSessionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'group_id' => $this->group_id,
            'course_session_id' => $this->course_session_id,
            'instructor_status' => $this->instructor_status?->value ?? (string) $this->instructor_status,
            'ended_at' => $this->ended_at?->toISOString(),
            'ended_by' => $this->ended_by,
            'session' => new SessionResource($this->whenLoaded('courseSession')),
        ];
    }
}
