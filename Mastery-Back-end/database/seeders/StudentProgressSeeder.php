<?php

namespace Database\Seeders;

use App\Enums\RoleEnum;
use App\Models\Enrollment;
use App\Models\Group;
use App\Models\Student;
use App\Models\StudentProgress;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class StudentProgressSeeder extends Seeder
{
    public function run(): void
    {
        // 1. Ensure active groups exist
        $group1 = Group::firstOrCreate(
            ['name' => 'group_001'],
            ['status' => 'active']
        );
        $group2 = Group::firstOrCreate(
            ['name' => 'group_002'],
            ['status' => 'active']
        );

        // 2. Define single important student (student@amit.learning)
        $studentsData = [
            [
                'name' => 'Student',
                'email' => 'student@amit.learning',
                'external_id' => 'std_000',
                'group_id' => 'group_001',
                'group' => $group1,
                'diploma_id' => 'testing_diploma',
                'current_module' => 1,
                'current_session' => 1,
            ],
        ];

        foreach ($studentsData as $data) {
            // User account
            $user = User::updateOrCreate(
                ['email' => $data['email']],
                [
                    'name' => $data['name'],
                    'password' => Hash::make('12345678'),
                ]
            );
            $user->syncRoles([RoleEnum::STUDENT->value]);

            // Student model record
            $student = Student::updateOrCreate(
                ['user_id' => $user->id],
                [
                    'external_id' => $data['external_id'],
                    'full_name' => $data['name'],
                    'status' => 'active',
                ]
            );

            // Enrollment mapping student to group
            Enrollment::updateOrCreate(
                [
                    'student_id' => $student->id,
                    'group_id' => $data['group']->id,
                ],
                [
                    'status' => 'active',
                    'enrolled_at' => now(),
                ]
            );

            // StudentProgress record for Chatbot AI scope
            StudentProgress::updateOrCreate(
                [
                    'student_id' => (string) $student->id,
                    'group_id' => $data['group_id'],
                ],
                [
                    'diploma_id' => $data['diploma_id'],
                    'current_module' => $data['current_module'],
                    'current_session' => $data['current_session'],
                    'status' => 'enrolled',
                ]
            );

            // Also add string student_id mapping for backward compatibility
            StudentProgress::updateOrCreate(
                [
                    'student_id' => $data['external_id'],
                    'group_id' => $data['group_id'],
                ],
                [
                    'diploma_id' => $data['diploma_id'],
                    'current_module' => $data['current_module'],
                    'current_session' => $data['current_session'],
                    'status' => 'enrolled',
                ]
            );
        }
    }
}
