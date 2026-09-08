<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class EnrolmentResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'student_id' => $this->student_id,
            'crm_group_id' => $this->crm_group_id,
            'round_id' => $this->round_id,
            'crm_external_id' => $this->crm_external_id,
            'status' => $this->status,
            'enrolled_at' => $this->enrolled_at,
            'withdrawn_at' => $this->withdrawn_at,
            'last_synced_at' => $this->last_synced_at,
        ];
    }
}
