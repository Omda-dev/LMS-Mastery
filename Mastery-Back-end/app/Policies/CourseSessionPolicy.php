<?php

namespace App\Policies;

use App\Enums\RoleEnum;
use App\Models\CourseSession;
use App\Models\User;

class CourseSessionPolicy
{
    public function view(User $user, CourseSession $session): bool
    {
        return $this->isAcademicAdministrator($user)
            || $this->withinInstructorScope($user, $session);
    }

    public function update(User $user, CourseSession $session): bool
    {
        return $user->can('session.update')
            && ($this->isAcademicAdministrator($user) || $this->withinInstructorScope($user, $session));
    }

    public function publish(User $user, CourseSession $session): bool
    {
        return $user->can('session.publish')
            && ($this->isAcademicAdministrator($user) || $this->withinInstructorScope($user, $session));
    }

    public function duplicate(User $user, CourseSession $session): bool
    {
        return $user->can('session.create')
            && ($this->isAcademicAdministrator($user) || $this->withinInstructorScope($user, $session));
    }

    private function isAcademicAdministrator(User $user): bool
    {
        return $user->hasRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value);
    }

    private function withinInstructorScope(
        User $user,
        CourseSession $session
    ): bool {
        return $session->instructorScopes()
            ->where('instructor_id', $user->id)
            ->exists();
    }
}
