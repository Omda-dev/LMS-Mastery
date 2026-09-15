<?php

namespace App\Policies;

use App\Enums\RoleEnum;
use App\Models\DailyPlan;
use App\Models\User;

class DailyPlanPolicy
{
    public function view(User $user, DailyPlan $plan): bool
    {
        if ($user->hasRole([
            RoleEnum::INSTRUCTOR->value,
            RoleEnum::ACADEMIC_ADMINISTRATOR->value,
            RoleEnum::SYSTEM_ADMINISTRATOR->value,
        ])) {
            return true;
        }

        $student = $user->resolveStudentProfile();

        return $student && $student->id === $plan->student_id;
    }

    public function update(User $user, DailyPlan $plan): bool
    {
        $student = $user->resolveStudentProfile();

        return $student && $student->id === $plan->student_id;
    }
}
