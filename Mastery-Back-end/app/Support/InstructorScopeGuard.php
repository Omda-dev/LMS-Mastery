<?php

namespace App\Support;

use App\Enums\RoleEnum;
use App\Models\AttemptAnswer;
use App\Models\AcademicScopeAssignment;
use App\Models\Enrollment;
use App\Models\GradeProposal;
use App\Models\InstructorScope;
use App\Models\Student;
use App\Models\User;

class InstructorScopeGuard
{
    public function isPrivilegedAdmin(User $user): bool
    {
        return $user->hasRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value);
    }

    public function isInstructor(User $user): bool
    {
        return $user->hasRole(RoleEnum::INSTRUCTOR->value) || $this->isPrivilegedAdmin($user);
    }

    public function studentIdsInScope(User $user): array
    {
        if ($this->isPrivilegedAdmin($user)) {
            return Student::query()->pluck('id')->all();
        }

        return InstructorScope::query()
            ->where('instructor_id', $user->id)
            ->with(['crmGroup.enrolments', 'course.crmGroups.enrolments'])
            ->get()
            ->flatMap(function (InstructorScope $scope) {
                if ($scope->crm_group_id) {
                    return $scope->crmGroup?->enrolments?->pluck('student_id') ?? collect();
                }

                return $scope->course?->crmGroups
                    ?->flatMap(fn ($group) => $group->enrolments->pluck('student_id'))
                    ?? collect();
            })
            ->unique()
            ->merge($this->studentsFromLocalAcademicScope($user))
            ->unique()
            ->values()
            ->all();
    }

    private function studentsFromLocalAcademicScope(User $user): array
    {
        return AcademicScopeAssignment::query()
            ->where('user_id', $user->id)
            ->get()
            ->flatMap(function (AcademicScopeAssignment $scope) {
                $groupIds = $scope->group_id
                    ? collect([$scope->group_id])
                    : \App\Models\Group::query()->where('academic_node_id', $scope->diploma_node_id)->pluck('id');

                return Enrollment::query()
                    ->whereIn('group_id', $groupIds)
                    ->where('status', 'active')
                    ->pluck('student_id');
            })
            ->unique()
            ->values()
            ->all();
    }

    public function canAccessStudent(User $user, ?Student $student): bool
    {
        if (! $student) {
            return false;
        }

        if ($this->isPrivilegedAdmin($user)) {
            return true;
        }

        if (! $user->hasRole(RoleEnum::INSTRUCTOR->value)) {
            return false;
        }

        return in_array($student->id, $this->studentIdsInScope($user), true);
    }

    public function canAccessAttemptAnswer(User $user, AttemptAnswer $answer): bool
    {
        $answer->loadMissing('attempt.student');

        return $this->canAccessStudent($user, $answer->attempt?->student);
    }

    public function canAccessProposal(User $user, GradeProposal $proposal): bool
    {
        $proposal->loadMissing('answer.attempt.student');

        return $this->canAccessAttemptAnswer($user, $proposal->answer);
    }
}
