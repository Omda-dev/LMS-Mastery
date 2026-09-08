<?php

namespace App\Listeners;

use App\Actions\Mastery\ProcessGradedAttempt;
use App\Models\Attempt;

/**
 * Domain logic lives in ProcessGradedAttempt.
 * This class is retained so existing references keep working, but it is not
 * an event listener — ProcessMasteryAfterAttemptGraded is canonical.
 */
class UpdateMasteryAfterAttemptGraded
{
    public function __construct(
        private readonly ProcessGradedAttempt $action,
    ) {
    }

    public function process(Attempt $attempt): void
    {
        $this->action->handle($attempt);
    }
}
