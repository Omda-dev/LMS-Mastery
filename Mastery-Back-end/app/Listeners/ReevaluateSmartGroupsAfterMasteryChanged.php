<?php

namespace App\Listeners;

use App\Actions\Groups\ReevaluateSmartGroupsForStudent;
use App\Events\MasteryScoreChanged;

class ReevaluateSmartGroupsAfterMasteryChanged
{
    public function __construct(
        private readonly ReevaluateSmartGroupsForStudent $action,
    ) {
    }

    public function handle(
        MasteryScoreChanged $event
    ): void {
        $this->action->handle(
            $event->masteryScore->student_id
        );
    }
}