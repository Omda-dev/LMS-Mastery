<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class MasteryEvidenceResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'topic_id' => $this->topic_id,
            'attempt_answer_id' => $this->attempt_answer_id,
            'raw_score' => $this->raw_score,
            'difficulty_weight' => $this->difficulty_weight,
            'recency_weight' => $this->recency_weight,
            'observation_weight' => $this->observation_weight,
            'contribution_weight' => $this->contribution_weight,
            'observed_at' => $this->observed_at,
        ];
    }
}
