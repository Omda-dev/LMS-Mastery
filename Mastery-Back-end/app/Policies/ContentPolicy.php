<?php

namespace App\Policies;

use App\Enums\RoleEnum;
use App\Models\Content;
use App\Models\User;

class ContentPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('content.view');
    }

    public function view(User $user, Content $content): bool
    {
        return $user->can('content.view');
    }

    public function create(User $user): bool
    {
        return $user->can('content.create');
    }

    public function update(User $user, Content $content): bool
    {
        if ($this->isPrivilegedAdmin($user)) {
            return $user->can('content.update');
        }

        if ($user->hasRole(RoleEnum::INSTRUCTOR->value) && $user->can('content.update')) {
            return strtolower((string) $content->status) !== 'published';
        }

        return false;
    }

    public function delete(User $user, Content $content): bool
    {
        return $this->isSystemAdministrator($user) && $user->can('content.delete');
    }

    public function approve(User $user, Content $content): bool
    {
        return $this->isPrivilegedAdmin($user);
    }

    public function reject(User $user, Content $content): bool
    {
        return $this->approve($user, $content);
    }

    private function isPrivilegedAdmin(User $user): bool
    {
        return $user->hasAnyRole([
            RoleEnum::ACADEMIC_ADMINISTRATOR->value,
            RoleEnum::SYSTEM_ADMINISTRATOR->value,
        ]);
    }

    private function isSystemAdministrator(User $user): bool
    {
        return $user->hasRole(RoleEnum::SYSTEM_ADMINISTRATOR->value);
    }
}
