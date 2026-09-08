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
        }

    }
}
