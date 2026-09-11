<?php

namespace Database\Seeders;

use App\Enums\RoleEnum;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class RolesAndPermissionsSeeder extends Seeder
{
    /**
     * @var list<string>
     */
    public const PERMISSIONS = [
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

    public function run(): void
    {
        $this->call(PermissionSeeder::class);
        $this->call(RoleSeeder::class);

        foreach (self::matrix() as $roleName => $permissions) {
            $role = Role::findByName($roleName, 'api');
            $role->syncPermissions(
                collect($permissions)->map(
                    fn (string $name) => Permission::findByName($name, 'api')
                )
            );
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * @return array<string, list<string>>
     */
    public static function matrix(): array
    {
        return [
            RoleEnum::STUDENT->value => [
                'courses.view',
                'content.view',
                'students.view',
            ],
            RoleEnum::INSTRUCTOR->value => [
                'courses.view',
                'courses.create',
                'courses.update',
                'content.view',
                'content.create',
                'content.update',
                'students.view',
                'instructors.view',
                'question.create',
                'question.update',
                'question.submit_review',
                'material.upload',
                'material.update',
                'placement.manage',
                'assignment.create',
                'assessment.create',
                'assessment.update',
                'grading.grade',
                'grading.propose',
                'structure.update',
                'session.create',
                'session.update',
                'session.publish',
            ],
            RoleEnum::CONTENT_REVIEWER->value => [
                'courses.view',
                'content.view',
                'content.review',
                'question.approve',
                'question.reject',
                // Phase QB-UX-1/2, product decision 2: Retire is Academic
                // Administrator only. Content Reviewer previously held
                // question.retire even though nothing checked it yet — now
                // that QuestionPolicy::retire()/retireAny()/reopen() do,
                // this grant is removed to match the fixed decision.
                'material.review',
                'material.delete',
            ],
            RoleEnum::ACADEMIC_ADMINISTRATOR->value => [
                'users.view',
                'users.update',
                'courses.view',
                'courses.create',
                'courses.update',
                'content.view',
                'content.create',
                'content.update',
                'content.review',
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
                'user.import',
                'session.create',
                'session.update',
                'session.publish',
                'session.delete',
            ],
            RoleEnum::SYSTEM_ADMINISTRATOR->value => [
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
                'user.manage',
                'user.import',
                'user.assign_role',
                'session.delete',
            ],
        ];
    }
}
