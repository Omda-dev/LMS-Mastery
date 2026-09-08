<?php

namespace App\Actions\Groups;

use App\Enums\GroupStatus;
use App\Enums\GroupType;
use App\Models\MasteryGroup;
use App\Models\MasteryScore;

class ReevaluateSmartGroups
{
    public function __construct(
        private readonly ReevaluateSmartGroupsForStudent $forStudent,
    ) {
    }

    public function handle(MasteryScore $masteryScore): void
    {
        $this->forStudent->handle($masteryScore->student_id);
    }
}
