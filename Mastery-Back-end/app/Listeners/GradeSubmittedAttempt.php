<?php

namespace App\Listeners;

use App\Actions\Grading\GradeAttempt;
use App\Events\AttemptSubmitted;

class GradeSubmittedAttempt
{
    public function __construct(
        private readonly GradeAttempt $gradeAttempt,
    ) {
    }

    public function handle(AttemptSubmitted $event): void
    {
        $this->gradeAttempt->handle($event->attempt);
    }
}