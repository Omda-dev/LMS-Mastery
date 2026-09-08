<?php

namespace App\Listeners;

use App\Actions\Mastery\ProcessGradedAttempt;
use App\Events\AttemptFullyGraded;

class ProcessMasteryAfterAttemptGraded
{
    public function __construct(
        private readonly ProcessGradedAttempt $action,
    ) {
    }

    public function handle(AttemptFullyGraded $event): void
    {
        $this->action->handle($event->attempt);
    }
}
