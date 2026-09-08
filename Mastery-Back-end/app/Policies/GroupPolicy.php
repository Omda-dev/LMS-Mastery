<?php

namespace App\Policies;

use App\Enums\RoleEnum;
use App\Models\Group;
use App\Models\User;

class GroupPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasAnyRole([
            RoleEnum::INSTRUCTOR->value,
            RoleEnum::ACADEMIC_ADMINISTRATOR->value,
            RoleEnum::ADMINISTRATOR->value,
        ]);
    }

    public function view(User $user, Group $group): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $this->canManage($user);
    }

    public function update(User $user, Group $group): bool
    {
        return $this->canManage($user);
    }

    public function delete(User $user, Group $group): bool
    {
        return $this->canManage($user);
    }

    private function canManage(User $user): bool
    {
        return $user->hasRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value);
    }
}
