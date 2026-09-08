<?php

namespace App\Actions\Attempt;

use App\Models\Attempt;
use App\Services\Assessment\AttemptLifecycleService;
use RuntimeException;

class SubmitAttempt
{
    public function __construct(
        private readonly AttemptLifecycleService $lifecycle,
    ) {
    }

    public function handle(
        Attempt $attempt,
        string $studentId,
    ): Attempt {
        if ($attempt->student_id !== $studentId) {
            throw new RuntimeException('Attempt not found.');
        }

        return $this->lifecycle->submit($attempt);
    }
}
