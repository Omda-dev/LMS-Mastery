<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Models\AcademicNode;
use App\Models\AcademicScopeAssignment;
use App\Models\Enrollment;
use App\Models\Group;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AcademicScopeApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_academic_administrator_assigns_diploma_and_group_to_student_and_instructor(): void
    {
        $admin = $this->userWithRole(RoleEnum::ACADEMIC_ADMINISTRATOR);
        $student = $this->userWithRole(RoleEnum::STUDENT);
        $instructor = $this->userWithRole(RoleEnum::INSTRUCTOR);
        $diploma = AcademicNode::query()->create([
            'level' => 'diploma',
            'title' => 'Full Stack',
            'status' => 'active',
        ]);
        $group = Group::query()->create([
            'name' => 'Cohort A',
            'academic_node_id' => $diploma->id,
            'status' => 'active',
        ]);
        Sanctum::actingAs($admin, ['*']);

        $this->putJson("/api/admin/users/{$student->id}/academic-scope", [
            'diploma_node_id' => $diploma->id,
            'group_id' => $group->id,
        ])
            ->assertOk()
            ->assertJsonPath('data.academic_scope.diploma_node_id', $diploma->id)
            ->assertJsonPath('data.academic_scope.group_id', $group->id)
            ->assertJsonPath('data.academic_scope.diploma', 'Full Stack')
            ->assertJsonPath('data.academic_scope.group', 'Cohort A');

        $this->putJson("/api/admin/users/{$instructor->id}/academic-scope", [
            'diploma_node_id' => $diploma->id,
            'group_id' => $group->id,
        ])
            ->assertOk()
            ->assertJsonPath('data.academic_scope.diploma_node_id', $diploma->id)
            ->assertJsonPath('data.academic_scope.group_id', $group->id);

        $this->assertDatabaseHas('academic_scope_assignments', [
            'user_id' => $student->id,
            'diploma_node_id' => $diploma->id,
            'group_id' => $group->id,
        ]);
        $this->assertDatabaseHas('academic_scope_assignments', [
            'user_id' => $instructor->id,
            'diploma_node_id' => $diploma->id,
            'group_id' => $group->id,
        ]);
        $this->assertTrue(Enrollment::query()->where('group_id', $group->id)->where('status', 'active')->exists());

        $this->getJson('/api/admin/users?per_page=100')
            ->assertOk()
            ->assertJsonFragment(['email' => $student->email])
            ->assertJsonFragment(['group_id' => $group->id]);
    }

    public function test_academic_scope_requires_group_and_matching_diploma(): void
    {
        $admin = $this->userWithRole(RoleEnum::ACADEMIC_ADMINISTRATOR);
        $student = $this->userWithRole(RoleEnum::STUDENT);
        $diploma = AcademicNode::query()->create([
            'level' => 'diploma',
            'title' => 'Full Stack',
            'status' => 'active',
        ]);
        $otherDiploma = AcademicNode::query()->create([
            'level' => 'diploma',
            'title' => 'Data',
            'status' => 'active',
        ]);
        $group = Group::query()->create([
            'name' => 'Cohort A',
            'academic_node_id' => $otherDiploma->id,
            'status' => 'active',
        ]);
        Sanctum::actingAs($admin, ['*']);

        $this->putJson("/api/admin/users/{$student->id}/academic-scope", [
            'diploma_node_id' => $diploma->id,
        ])->assertUnprocessable();

        $this->putJson("/api/admin/users/{$student->id}/academic-scope", [
            'diploma_node_id' => $diploma->id,
            'group_id' => $group->id,
        ])->assertStatus(422);

        $this->assertSame(0, AcademicScopeAssignment::query()->count());
    }

    public function test_academic_administrator_can_assign_multiple_groups_to_an_instructor_in_one_diploma(): void
    {
        $admin = $this->userWithRole(RoleEnum::ACADEMIC_ADMINISTRATOR);
        $instructor = $this->userWithRole(RoleEnum::INSTRUCTOR);
        $diploma = AcademicNode::query()->create([
            'level' => 'diploma',
            'title' => 'Full Stack',
            'status' => 'active',
        ]);
        $firstGroup = Group::query()->create(['name' => 'Cohort A', 'academic_node_id' => $diploma->id, 'status' => 'active']);
        $secondGroup = Group::query()->create(['name' => 'Cohort B', 'academic_node_id' => $diploma->id, 'status' => 'active']);
        Sanctum::actingAs($admin, ['*']);

        $this->putJson("/api/admin/users/{$instructor->id}/academic-scope", [
            'diploma_node_id' => $diploma->id,
            'group_ids' => [$firstGroup->id, $secondGroup->id],
        ])->assertOk()
            ->assertJsonCount(2, 'data.academic_scopes')
            ->assertJsonPath('data.academic_scope.diploma_node_id', $diploma->id);

        $this->assertSame(2, AcademicScopeAssignment::query()->where('user_id', $instructor->id)->count());
    }

    public function test_academic_scope_rejects_an_ended_group(): void
    {
        $admin = $this->userWithRole(RoleEnum::ACADEMIC_ADMINISTRATOR);
        $student = $this->userWithRole(RoleEnum::STUDENT);
        $instructor = $this->userWithRole(RoleEnum::INSTRUCTOR);
        $diploma = AcademicNode::query()->create([
            'level' => 'diploma',
            'title' => 'Full Stack',
            'status' => 'active',
        ]);
        $endedGroup = Group::query()->create([
            'name' => 'Cohort End',
            'academic_node_id' => $diploma->id,
            'status' => 'end',
        ]);
        Sanctum::actingAs($admin, ['*']);

        $this->putJson("/api/admin/users/{$student->id}/academic-scope", [
            'diploma_node_id' => $diploma->id,
            'group_id' => $endedGroup->id,
        ])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Only active groups can be assigned.');

        $this->putJson("/api/admin/users/{$instructor->id}/academic-scope", [
            'diploma_node_id' => $diploma->id,
            'group_ids' => [$endedGroup->id],
        ])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Only active groups can be assigned.');

        $this->assertSame(0, AcademicScopeAssignment::query()->count());
    }

    public function test_academic_administrator_can_clear_student_and_instructor_scope(): void
    {
        $admin = $this->userWithRole(RoleEnum::ACADEMIC_ADMINISTRATOR);
        $student = $this->userWithRole(RoleEnum::STUDENT);
        $instructor = $this->userWithRole(RoleEnum::INSTRUCTOR);
        $diploma = AcademicNode::query()->create([
            'level' => 'diploma',
            'title' => 'Full Stack',
            'status' => 'active',
        ]);
        $group = Group::query()->create([
            'name' => 'Cohort A',
            'academic_node_id' => $diploma->id,
            'status' => 'active',
        ]);
        Sanctum::actingAs($admin, ['*']);
        $this->putJson("/api/admin/users/{$student->id}/academic-scope", [
            'diploma_node_id' => $diploma->id,
            'group_id' => $group->id,
        ])->assertOk();
        $this->putJson("/api/admin/users/{$instructor->id}/academic-scope", [
            'diploma_node_id' => $diploma->id,
            'group_id' => $group->id,
        ])->assertOk();

        $this->putJson("/api/admin/users/{$student->id}/academic-scope", [
            'diploma_node_id' => null,
            'group_id' => null,
            'group_ids' => [],
        ])
            ->assertOk()
            ->assertJsonPath('data.academic_scope', null)
            ->assertJsonPath('data.academic_scopes', []);

        $this->putJson("/api/admin/users/{$instructor->id}/academic-scope", [
            'diploma_node_id' => null,
            'group_ids' => [],
        ])
            ->assertOk()
            ->assertJsonPath('data.academic_scope', null);

        $this->assertSame(0, AcademicScopeAssignment::query()->count());
    }

    public function test_ending_a_group_clears_user_scope_assignments(): void
    {
        $admin = $this->userWithRole(RoleEnum::ACADEMIC_ADMINISTRATOR);
        $student = $this->userWithRole(RoleEnum::STUDENT);
        $diploma = AcademicNode::query()->create([
            'level' => 'diploma',
            'title' => 'Full Stack',
            'status' => 'active',
        ]);
        $group = Group::query()->create([
            'name' => 'Cohort A',
            'academic_node_id' => $diploma->id,
            'status' => 'active',
        ]);
        Sanctum::actingAs($admin, ['*']);
        $this->putJson("/api/admin/users/{$student->id}/academic-scope", [
            'diploma_node_id' => $diploma->id,
            'group_id' => $group->id,
        ])->assertOk();

        $this->patchJson("/api/academic/groups/{$group->id}", ['status' => 'end'])->assertOk();

        $this->assertSame(0, AcademicScopeAssignment::query()->where('user_id', $student->id)->count());
        $this->getJson('/api/admin/users?per_page=100')
            ->assertOk()
            ->assertJsonFragment(['email' => $student->email, 'academic_scope' => null]);
    }

    public function test_instructor_can_list_students_in_an_assigned_group(): void
    {
        $admin = $this->userWithRole(RoleEnum::ACADEMIC_ADMINISTRATOR);
        $student = $this->userWithRole(RoleEnum::STUDENT);
        $student->update(['name' => 'Mona Student']);
        $instructor = $this->userWithRole(RoleEnum::INSTRUCTOR);
        $outsider = $this->userWithRole(RoleEnum::INSTRUCTOR);
        $diploma = AcademicNode::query()->create([
            'level' => 'diploma',
            'title' => 'Full Stack',
            'status' => 'active',
        ]);
        $group = Group::query()->create([
            'name' => 'Cohort A',
            'academic_node_id' => $diploma->id,
            'status' => 'active',
        ]);
        Sanctum::actingAs($admin, ['*']);
        $this->putJson("/api/admin/users/{$student->id}/academic-scope", [
            'diploma_node_id' => $diploma->id,
            'group_id' => $group->id,
        ])->assertOk();
        $this->putJson("/api/admin/users/{$instructor->id}/academic-scope", [
            'diploma_node_id' => $diploma->id,
            'group_id' => $group->id,
        ])->assertOk();

        Sanctum::actingAs($instructor, ['*']);
        $this->getJson("/api/instructor/groups/{$group->id}/students")
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.count', 1)
            ->assertJsonPath('data.group.name', 'Cohort A')
            ->assertJsonPath('data.items.0.name', 'Mona Student');

        Sanctum::actingAs($outsider, ['*']);
        $this->getJson("/api/instructor/groups/{$group->id}/students")
            ->assertForbidden();
    }

    private function userWithRole(RoleEnum $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role->value);

        return $user;
    }
}
