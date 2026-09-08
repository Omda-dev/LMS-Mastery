<?php

namespace Database\Seeders;

use App\Models\User;
use App\Models\UserNotification;
use Illuminate\Database\Seeder;

class PortalDemoSeeder extends Seeder
{
    public function run(): void
    {
        User::query()->each(function (User $user): void {
            if (UserNotification::where('user_id', $user->id)->exists()) return;
            foreach ([
                ['type' => 'deadline', 'title' => 'Assignment reminder', 'message' => 'Review your upcoming assignment and submit before the deadline.'],
                ['type' => 'course', 'title' => 'Learning material available', 'message' => 'A new learning material is ready in your assigned scope.'],
                ['type' => 'progress', 'title' => 'Weekly progress', 'message' => 'Open your learning profile to review this week’s progress.'],
            ] as $item) {
                UserNotification::create(['user_id' => $user->id, ...$item]);
            }
        });
    }
}

