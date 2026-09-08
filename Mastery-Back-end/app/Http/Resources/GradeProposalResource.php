<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class GradeProposalResource extends JsonResource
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
            'attempt_answer_id' => $this->attempt_answer_id,
            'model_version' => $this->model_version,
            'proposed_marks' => $this->proposed_marks,
            'confidence' => $this->confidence,
            'justification' => $this->justification,
            'status' => $this->status?->value ?? $this->status,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            'decisions' => GradeProposalDecisionResource::collection(
                $this->whenLoaded('decisions')
            ),
        ];
    }
}
