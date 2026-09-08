<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class GradeProposalDecisionResource extends JsonResource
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
            'proposal_id' => $this->proposal_id,
            'decision' => $this->decision,
            'final_marks' => $this->final_marks,
            'adjustment' => $this->adjustment,
            'decided_by' => $this->decided_by,
            'decided_at' => $this->decided_at,
            'reason' => $this->reason,
        ];
    }
}
