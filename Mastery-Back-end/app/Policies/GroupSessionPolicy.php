<?php

namespace App\Policies;

use App\Enums\RoleEnum;
use App\Models\CourseSession;
use App\Models\Group;
use App\Models\User;

class GroupSessionPolicy
{
    public function endSession(User $user, Group $group, CourseSession $session): bool
    {
        if ($user->hasAnyRole([
            RoleEnum::ACADEMIC_ADMINISTRATOR->value,
            RoleEnum::SYSTEM_ADMINISTRATOR->value,
        ])) {
            return true;
        }

        if (! $user->hasRole(RoleEnum::INSTRUCTOR->value)) {
            return false;
        }

        $isAssigned = $user->academicScopeAssignments()
            ->where('group_id', $group->id)
            ->exists();

        if ($isAssigned) {
            return true;
        }

        return $user->instructorScopes()
            ->where(function ($query) use ($group) {
                $query->where('crm_group_id', $group->id)
                      ->orWhere('course_id', $group->academic_node_id);
            })
            ->exists();
    }
}
