<?php

namespace App\Observers;

use App\Enums\RoleEnum;
use App\Models\User;

class UserObserver
{
    public function created(User $user): void
    {
        app()->terminating(function () use ($user): void {
            $fresh = User::query()->find($user->id);
            if ($fresh?->hasRole(RoleEnum::STUDENT->value)) {
                $fresh->ensureStudentProfile();
            }
        });
    }
}
