<?php

namespace App\Listeners;

use App\Events\MasteryScoreChanged;
use App\Models\MasteryScoreSnapshot;

class RecordMasteryScoreSnapshot
{
    public function handle(MasteryScoreChanged $event): void
    {
        $score = $event->masteryScore;

        MasteryScoreSnapshot::query()->updateOrCreate(
            [
                'mastery_score_id' => $score->id,
                'captured_at' => now()->toDateString(),
            ],
            [
                'score' => $score->score,
                'band' => $score->band?->value ?? $score->band,
                'evidence_count' => $score->evidence_count,
            ],
        );
    }
}
