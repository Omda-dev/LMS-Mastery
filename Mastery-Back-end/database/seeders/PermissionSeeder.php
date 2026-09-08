<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;

class PermissionSeeder extends Seeder
{
    public function run(): void
    {
        $permissions = [
            'users.view',
            'users.create',
            'users.update',
            'users.delete',
            'courses.view',
            'courses.create',
            'courses.update',
            'courses.delete',
            'content.view',
            'content.create',
            'content.update',
            'content.delete',
            'content.review',
            'students.view',
            'instructors.view',
            'question.create',
            'question.update',
            'question.submit_review',
            'question.approve',
            'question.reject',
            'question.retire',
            'material.upload',
            'material.update',
            'material.delete',
            'material.review',
            'structure.create',
            'structure.update',
            'structure.delete',
            'placement.manage',
            'assignment.create',
            'assessment.create',
            'assessment.update',
            'assessment.publish',
            'assessment.assemble',
            'assessment.release',
            'taxonomy.manage',
            'user.manage',
            'user.import',
            'user.assign_role',
            'grading.grade',
            'grading.propose',
            'session.create',
            'session.update',
            'session.publish',
            'session.delete',
        ];

        foreach ($permissions as $permission) {
            Permission::firstOrCreate([
                'name' => $permission,
                'guard_name' => 'api',
            ]);
        }
    }
}
