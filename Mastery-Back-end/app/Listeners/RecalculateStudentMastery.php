<?php

namespace App\Listeners;

use App\Actions\Mastery\RecalculateMastery;
use App\Events\MasteryEvidenceChanged;

class RecalculateStudentMastery
{
    public function __construct(
        private readonly RecalculateMastery $recalculateMastery,
    ) {
    }

    public function handle(MasteryEvidenceChanged $event): void
    {
        $this->recalculateMastery->handle(
            $event->evidence->student_id,
            $event->evidence->topic_id
        );
    }
}
