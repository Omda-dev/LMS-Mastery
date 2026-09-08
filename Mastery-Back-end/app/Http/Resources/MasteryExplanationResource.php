<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class MasteryExplanationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'topic' => $this->resource['topic']
                ? [
                    'id' => $this->resource['topic']->id,
                    'name' => $this->resource['topic']->name,
                ]
                : null,

            'score' => $this->resource['score'] ?? null,
            'band' => $this->resource['band'] ?? null,
            'confidence' => $this->resource['confidence'] ?? null,
            'observation_count' => $this->resource['observation_count'] ?? 0,
            'calculated_at' => $this->resource['calculated_at'] ?? null,
            'summary' => $this->resource['summary'] ?? null,

            'evidence' => collect(
                $this->resource['evidence']
            )->map(function ($evidence) {
                return [
                    'id' => $evidence->id,
                    'raw_score' => $evidence->raw_score,
                    'difficulty_weight' =>
                        $evidence->difficulty_weight,
                    'recency_weight' =>
                        $evidence->recency_weight,
                    'observation_weight' =>
                        $evidence->observation_weight,
                    'contribution_weight' =>
                        $evidence->contribution_weight,
                    'observed_at' =>
                        $evidence->observed_at,

                    'attempt_answer_id' =>
                        $evidence->attempt_answer_id,

                    'assessment' =>
                        $evidence->attemptAnswer?->attempt?->assessment
                            ? [
                                'id' =>
                                    $evidence->attemptAnswer->attempt->assessment->id,
                                'title' =>
                                    $evidence->attemptAnswer->attempt->assessment->title,
                            ]
                            : null,
                ];
            })->values(),
        ];
    }
}