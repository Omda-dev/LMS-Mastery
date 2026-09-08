<?php

namespace App\Console\Commands;

use App\Actions\Mastery\RecalculateMastery;
use App\Models\MasteryScore;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('mastery:recalculate-all')]
#[Description('Recompute every stored mastery score from its evidence (run after changing the weighting config)')]
class RecalculateAllMastery extends Command
{
    public function handle(RecalculateMastery $action): int
    {
        $pairs = MasteryScore::query()->get(['student_id', 'topic_id']);

        $this->withProgressBar(
            $pairs,
            fn (MasteryScore $pair) => $action->handle($pair->student_id, $pair->topic_id),
        );

        $this->newLine(2);
        $this->info("Recalculated {$pairs->count()} mastery score(s).");

        return self::SUCCESS;
    }
}
