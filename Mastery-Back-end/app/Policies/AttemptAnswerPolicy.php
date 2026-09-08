<?php

namespace App\Policies;

use App\Models\AttemptAnswer;
use App\Models\User;
use App\Support\InstructorScopeGuard;

class AttemptAnswerPolicy
{
    public function __construct(
        private readonly InstructorScopeGuard $scopeGuard,
    ) {
    }

    public function grade(User $user, AttemptAnswer $answer): bool
    {
        return $this->scopeGuard->canAccessAttemptAnswer($user, $answer);
    }

    public function correct(User $user, AttemptAnswer $answer): bool
    {
        return $this->grade($user, $answer);
    }
}
