<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class MasteryScoreResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'topic_id' => $this->topic_id,
            'topic' => $this->whenLoaded(
                'topic',
                fn() => [
                    'id' => $this->topic->id,
                    'name' => $this->topic->name,
                ]
            ),
            'score' => $this->score,
            'band' => $this->band,
            'confidence' => $this->confidence,
            'evidence_count' => $this->evidence_count,
            'calculated_at' => $this->calculated_at,
            'trend' => $this->whenLoaded('snapshots', fn () => $this->snapshots->map(fn ($snapshot) => [
                'score' => $snapshot->score,
                'band' => $snapshot->band?->value ?? $snapshot->band,
                'captured_at' => $snapshot->captured_at?->toDateString(),
            ])->values()),
            'delta' => $this->whenLoaded('snapshots', function () {
                if ($this->snapshots->count() < 2) {
                    return null;
                }

                return round((float) $this->score - (float) $this->snapshots->first()->score, 1);
            }),
        ];
    }
}
