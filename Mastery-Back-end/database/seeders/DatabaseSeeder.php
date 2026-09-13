<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    public function run(): void
    {
        $this->call(RolesAndPermissionsSeeder::class);
        $this->call(AiServiceUserSeeder::class);
        $this->call(RoleUsersSeeder::class);

        if (app()->environment(['local', 'testing'])) {
            $this->call(TestApisSeeder::class);
            $this->call(PortalDemoSeeder::class);
            $this->call(MasteryDemoSeeder::class);
            $this->call(StudentProgressSeeder::class);

            // The group-isolated learning path needs a group with a released
            // session, and a diploma with a course of its own — without both, a
            // developer who has just pulled sees empty screens and reads them as
            // broken. Both are safe to re-run.
            $this->call(GroupLearningPathSeeder::class);
            $this->call(DiplomaSessionContentSeeder::class);
        }

    }
}
