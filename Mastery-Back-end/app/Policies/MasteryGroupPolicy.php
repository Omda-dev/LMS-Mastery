<?php

namespace App\Policies;

use App\Enums\RoleEnum;
use App\Models\MasteryGroup;
use App\Models\User;
use App\Support\InstructorScopeGuard;

class MasteryGroupPolicy
{
    public function __construct(
        private readonly InstructorScopeGuard $scopeGuard,
    ) {
    }

    public function view(User $user, MasteryGroup $group): bool
    {
        return $this->authorized($user, $group);
    }

    public function create(User $user): bool
    {
        return $this->scopeGuard->isInstructor($user);
    }

    public function update(User $user, MasteryGroup $group): bool
    {
        return $this->authorized($user, $group);
    }

    public function delete(User $user, MasteryGroup $group): bool
    {
        return $this->authorized($user, $group);
    }

    public function evaluate(User $user, MasteryGroup $group): bool
    {
        return $this->authorized($user, $group);
    }

    public function preview(User $user): bool
    {
        return $this->scopeGuard->isInstructor($user);
    }

    private function authorized(User $user, MasteryGroup $group): bool
    {
        if ($this->scopeGuard->isPrivilegedAdmin($user)) {
            return true;
        }

        if (! $user->hasRole(RoleEnum::INSTRUCTOR->value)) {
            return false;
        }

        if ((string) $group->created_by === (string) $user->id) {
            return true;
        }

        if ($group->delivery_scope_id) {
            return $user->instructorScopes()->whereKey($group->delivery_scope_id)->exists();
        }

        return $this->scopeGuard->isInstructor($user);
    }
}
