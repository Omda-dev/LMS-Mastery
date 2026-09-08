<?php

namespace App\Policies;

use App\Enums\RoleEnum;
use App\Models\Material;
use App\Models\User;

class MaterialPolicy
{
    public function view(
        User $user,
        Material $material
    ): bool {
        return $material->session
            ->instructorScopes()
            ->where('instructor_id', $user->id)
            ->exists();
    }

    public function update(
        User $user,
        Material $material
    ): bool {
        return $this->view($user, $material)
            && $user->can('material.update');
    }

    public function delete(
        User $user,
        Material $material
    ): bool {
        return $user->hasRole(RoleEnum::SYSTEM_ADMINISTRATOR->value)
            && $user->can('content.delete');
    }
}