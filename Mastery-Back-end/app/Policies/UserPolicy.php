<?php

namespace App\Policies;

use App\Enums\RoleEnum;
use App\Models\User;

class UserPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermissionTo('users.view') || $user->hasRole(RoleEnum::ADMINISTRATOR->value);
    }

    public function view(User $user, User $model): bool
    {
        return $user->id === $model->id || $user->can('users.view') || $user->hasRole(RoleEnum::ADMINISTRATOR->value);
    }

    public function create(User $user): bool
    {
        return $user->can('users.create') || $user->hasRole(RoleEnum::ADMINISTRATOR->value);
    }

    public function update(User $user, User $model): bool
    {
        return $user->id === $model->id || $user->can('users.update') || $user->hasRole(RoleEnum::ADMINISTRATOR->value);
    }

    public function delete(User $user, User $model): bool
    {
        return $user->id === $model->id || $user->can('users.delete') || $user->hasRole(RoleEnum::ADMINISTRATOR->value);
    }
}
