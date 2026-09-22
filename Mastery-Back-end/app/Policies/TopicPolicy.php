<?php

namespace App\Policies;

use App\Enums\RoleEnum;
use App\Models\Topic;
use App\Models\User;

class TopicPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasAnyRole([
            RoleEnum::INSTRUCTOR->value,
            RoleEnum::CONTENT_REVIEWER->value,
            RoleEnum::ACADEMIC_ADMINISTRATOR->value,
            RoleEnum::ADMINISTRATOR->value,
        ]);
    }

    public function viewTaxonomy(User $user): bool
    {
        return $user->hasAnyRole([
            RoleEnum::ACADEMIC_ADMINISTRATOR->value,
            RoleEnum::ADMINISTRATOR->value,
        ]);
    }

    public function create(User $user): bool
    {
        return $this->canManage($user);
    }

    public function update(User $user, Topic $topic): bool
    {
        return $this->canManage($user);
    }

    public function delete(User $user, Topic $topic): bool
    {
        return $this->canManage($user);
    }

    public function retire(User $user, Topic $topic): bool
    {
        return $this->canManage($user);
    }

    public function reactivate(User $user, Topic $topic): bool
    {
        return $this->canManage($user);
    }

    public function activate(User $user, Topic $topic): bool
    {
        return $this->canManage($user);
    }

    public function reorder(User $user): bool
    {
        return $this->canManage($user);
    }

    private function canManage(User $user): bool
    {
        return $user->hasRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value);
    }
}
