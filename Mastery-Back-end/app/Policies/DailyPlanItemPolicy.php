<?php

namespace App\Policies;

use App\Enums\RoleEnum;
use App\Models\DailyPlanItem;
use App\Models\User;

class DailyPlanItemPolicy
{
    private function isStaff(User $user): bool
    {
        return $user->hasRole([
            RoleEnum::INSTRUCTOR->value,
            RoleEnum::ACADEMIC_ADMINISTRATOR->value,
            RoleEnum::SYSTEM_ADMINISTRATOR->value,
        ]);
    }

    public function view(User $user, DailyPlanItem $item): bool
    {
        if ($this->isStaff($user)) {
            return true;
        }

        $student = $user->resolveStudentProfile();

        return $student && $item->plan && $student->id === $item->plan->student_id;
    }

    public function done(User $user, DailyPlanItem $item): bool
    {
        $student = $user->resolveStudentProfile();

        return $student && $item->plan && $student->id === $item->plan->student_id;
    }

    public function skip(User $user, DailyPlanItem $item): bool
    {
        if ($item->is_pinned) {
            return false;
        }

        $student = $user->resolveStudentProfile();

        return $student && $item->plan && $student->id === $item->plan->student_id;
    }

    public function shift(User $user, DailyPlanItem $item): bool
    {
        $student = $user->resolveStudentProfile();

        return $student && $item->plan && $student->id === $item->plan->student_id;
    }

    public function delete(User $user, DailyPlanItem $item): bool
    {
        if ($item->is_pinned) {
            return false;
        }

        $student = $user->resolveStudentProfile();

        return $student && $item->plan && $student->id === $item->plan->student_id;
    }

    public function pin(User $user, DailyPlanItem $item): bool
    {
        return $this->isStaff($user);
    }

    public function unpin(User $user, DailyPlanItem $item): bool
    {
        return $this->isStaff($user);
    }
}
