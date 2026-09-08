<?php

namespace App\Policies;

use App\Enums\RoleEnum;
use App\Models\Assessment;
use App\Models\User;

class AssessmentPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasAnyRole([
            RoleEnum::INSTRUCTOR->value,
            RoleEnum::ACADEMIC_ADMINISTRATOR->value,
        ]);
    }

    public function view(User $user, Assessment $assessment): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $user->hasAnyRole([
            RoleEnum::INSTRUCTOR->value,
            RoleEnum::ACADEMIC_ADMINISTRATOR->value,
        ]);
    }

    public function update(User $user, Assessment $assessment): bool
    {
        if ($user->hasRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value)) {
            return true;
        }

        return $user->hasRole(RoleEnum::INSTRUCTOR->value)
            && (string) $assessment->created_by === (string) $user->id;
    }

    public function publish(User $user, Assessment $assessment): bool
    {
        return $user->hasRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value);
    }

    public function assemble(User $user, Assessment $assessment): bool
    {
        return $user->hasRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value);
    }

    public function releaseResults(User $user, Assessment $assessment): bool
    {
        return $user->hasRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value);
    }
}
