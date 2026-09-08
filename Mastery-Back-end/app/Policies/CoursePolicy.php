<?php

namespace App\Policies;

use App\Enums\RoleEnum;
use App\Models\Course;
use App\Models\User;

class CoursePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('courses.view');
    }

    public function view(User $user, Course $course): bool
    {
        return $user->can('courses.view');
    }

    public function create(User $user): bool
    {
        return $user->can('courses.create');
    }

    public function update(User $user, Course $course): bool
    {
        if ($this->isPrivilegedAdmin($user)) {
            return $user->can('courses.update');
        }

        if ($user->hasRole(RoleEnum::INSTRUCTOR->value) && $user->can('courses.update')) {
            return ! $course->is_active;
        }

        return false;
    }

    public function approve(User $user, Course $course): bool
    {
        return $this->isPrivilegedAdmin($user);
    }

    public function delete(User $user, Course $course): bool
    {
        return $this->isSystemAdministrator($user) && $user->can('courses.delete');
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
