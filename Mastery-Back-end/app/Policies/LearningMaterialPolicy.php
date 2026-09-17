<?php

namespace App\Policies;

use App\Enums\RoleEnum;
use App\Models\LearningMaterial;
use App\Models\User;

class LearningMaterialPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('content.view') && ! $user->hasRole(RoleEnum::STUDENT->value);
    }

    public function view(User $user, LearningMaterial $material): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        if ($user->hasRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value)) {
            return true;
        }

        if ($user->hasRole(RoleEnum::INSTRUCTOR->value)) {
            return $user->academicScopeAssignments()
                ->whereNotNull('diploma_node_id')
                ->exists();
        }

        return $user->can('material.upload');
    }

    public function update(User $user, LearningMaterial $material): bool
    {
        if ($user->hasRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value)) {
            return true;
        }

        if (strtolower((string) $material->status) === 'published') {
            return false;
        }

        return $user->hasRole(RoleEnum::INSTRUCTOR->value)
            && (int) $material->uploaded_by === (int) $user->id;
    }

    public function approve(User $user, LearningMaterial $material): bool
    {
        return $this->canModerate($user);
    }

    public function delete(User $user, LearningMaterial $material): bool
    {
        return $this->canModerate($user);
    }

    /**
     * Class-level bulk-delete ability — mirrors QuestionPolicy's
     * retire()/retireAny() pairing. delete() above is instance-independent
     * (canModerate() never varies per material), so this exists purely to
     * authorize the whole bulk request once, the same way viewAny() already
     * does for a class-level check, without changing delete()'s own
     * single-material semantics at all.
     */
    public function deleteAny(User $user): bool
    {
        return $this->canModerate($user);
    }

    public function requestDeletion(User $user, LearningMaterial $material): bool
    {
        return $this->canModerate($user);
    }

    public function reviewDeletion(User $user, LearningMaterial $material): bool
    {
        return $this->canModerate($user);
    }

    private function canModerate(User $user): bool
    {
        return $user->hasAnyRole([
            RoleEnum::ACADEMIC_ADMINISTRATOR->value,
            RoleEnum::CONTENT_REVIEWER->value,
        ]);
    }
}
