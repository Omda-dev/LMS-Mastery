<?php

namespace Database\Seeders;

use App\Enums\RoleEnum;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class RoleUsersSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            $this->command->warn('RoleUsersSeeder is intended only for local/testing environments and must not be run in production.');

            return;
        }

        $users = [
            [
                'name' => 'Student',
                'email' => 'student@amit.learning',
                'legacy_emails' => ['amits@example.com'],
                'role' => RoleEnum::STUDENT,
            ],
            [
                'name' => 'Instructor',
                'email' => 'instructor@amit.learning',
                'legacy_emails' => ['amiti@example.com'],
                'role' => RoleEnum::INSTRUCTOR,
            ],
            [
                'name' => 'Content Reviewer',
                'email' => 'reviewer@amit.learning',
                'legacy_emails' => ['content.reviewer@amit.learning', 'amitc@example.com'],
                'role' => RoleEnum::CONTENT_REVIEWER,
            ],
            [
                'name' => 'Academic Administrator',
                'email' => 'academic.admin@amit.learning',
                'legacy_emails' => ['amitaa@example.com'],
                'role' => RoleEnum::ACADEMIC_ADMINISTRATOR,
            ],
            [
                'name' => 'System Administrator',
                'email' => 'system.admin@amit.learning',
                'legacy_emails' => ['amita@example.com'],
                'role' => RoleEnum::SYSTEM_ADMINISTRATOR,
            ],
        ];

        foreach ($users as $data) {
            $user = User::query()
                ->where('email', $data['email'])
                ->orWhereIn('email', $data['legacy_emails'])
                ->first();

            $attributes = [
                'name' => $data['name'],
                'email' => $data['email'],
                'password' => Hash::make('12345678'),
                'status' => 'active',
                'email_verified_at' => now(),
            ];

            if ($user) {
                $user->fill($attributes)->save();
            } else {
                $user = User::query()->create($attributes);
            }

            $user->syncRoles([$data['role']->value]);

            if ($data['role'] === RoleEnum::STUDENT) {
                \App\Models\Student::updateOrCreate(
                    ['user_id' => $user->id],
                    [
                        'external_id' => 'STD-0001',
                        'full_name' => $data['name'],
                        'status' => 'active',
                    ]
                );
            }
        }
    }
}
