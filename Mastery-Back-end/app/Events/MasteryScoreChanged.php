<?php

namespace App\Events;

use App\Models\MasteryScore;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class MasteryScoreChanged
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        public readonly MasteryScore $masteryScore,
    ) {
    }
}