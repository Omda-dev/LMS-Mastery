<?php

namespace App\Actions\Attempt;

use App\Models\Assessment;
use App\Models\Attempt;
use App\Models\Student;
use App\Services\Assessment\AttemptLifecycleService;

class StartAttempt
{
    public function __construct(
        private readonly AttemptLifecycleService $lifecycle,
    ) {
    }

    public function handle(
        Assessment $assessment,
        string $studentId,
    ): Attempt {
        $student = Student::query()->findOrFail($studentId);
        [$attempt, $resumed] = $this->lifecycle->startOrResume($assessment, $student);
        $attempt->wasRecentlyCreated = ! $resumed;

        return $attempt;
    }
}
