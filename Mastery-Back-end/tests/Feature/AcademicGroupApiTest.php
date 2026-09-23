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

class AcademicGroupApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_academic_administrator_can_create_a_group_for_a_diploma(): void
    {
        $admin = $this->userWithRole(RoleEnum::ACADEMIC_ADMINISTRATOR);
        $diploma = AcademicNode::query()->create([
            'level' => 'diploma',
            'title' => 'Web Development',
            'status' => 'active',
        ]);
        Sanctum::actingAs($admin, ['*']);

        $this->postJson('/api/academic/groups', [
            'name' => 'Cohort A',
            'diploma_id' => $diploma->id,
        ])
            ->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.name', 'Cohort A')
            ->assertJsonPath('data.diploma_id', $diploma->id)
            ->assertJsonPath('data.diploma.name', 'Web Development');

        $this->assertDatabaseHas('groups', [
            'name' => 'Cohort A',
            'academic_node_id' => $diploma->id,
            'status' => 'active',
        ]);
    }

    public function test_academic_administrator_can_create_multiple_groups_for_a_diploma(): void
    {
        $admin = $this->userWithRole(RoleEnum::ACADEMIC_ADMINISTRATOR);
        $diploma = AcademicNode::query()->create([
            'level' => 'diploma',
            'title' => 'Web Development',
            'status' => 'active',
        ]);
        Sanctum::actingAs($admin, ['*']);

        $this->postJson('/api/academic/groups', [
            'names' => ['Cohort A', 'Cohort B'],
            'diploma_id' => $diploma->id,
        ])
            ->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.0.name', 'Cohort A')
            ->assertJsonPath('data.1.name', 'Cohort B');

        $this->assertSame(2, Group::query()->where('academic_node_id', $diploma->id)->count());
    }

    public function test_duplicate_group_name_on_the_same_diploma_is_rejected(): void
    {
        $admin = $this->userWithRole(RoleEnum::ACADEMIC_ADMINISTRATOR);
        $diploma = AcademicNode::query()->create([
            'level' => 'diploma',
            'title' => 'Web Development',
            'status' => 'active',
        ]);
        Group::query()->create([
            'name' => 'Cohort A',
            'academic_node_id' => $diploma->id,
            'status' => 'active',
        ]);
        Sanctum::actingAs($admin, ['*']);

        $this->postJson('/api/academic/groups', [
            'name' => 'cohort a',
            'diploma_id' => $diploma->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('name');

        $this->postJson('/api/academic/groups', [
            'names' => ['Cohort A', 'Cohort B'],
            'diploma_id' => $diploma->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('names.0');

        $this->postJson('/api/academic/groups', [
            'names' => ['Night', 'night'],
            'diploma_id' => $diploma->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('names');
    }

    public function test_diplomas_dropdown_and_groups_list_include_parent_diploma(): void
    {
        $admin = $this->userWithRole(RoleEnum::ACADEMIC_ADMINISTRATOR);
        $diploma = AcademicNode::query()->create([
            'level' => 'diploma',
            'title' => 'Data Analysis',
            'status' => 'active',
        ]);
        Group::query()->create([
            'name' => 'Intake 1',
            'academic_node_id' => $diploma->id,
            'status' => 'active',
        ]);
        Sanctum::actingAs($admin, ['*']);

        $response = $this->getJson('/api/academic/diplomas')->assertOk();
        $items = collect($response->json('data.items'));
        $this->assertTrue($items->contains('id', $diploma->id));
        $this->assertTrue($items->contains('name', 'Data Analysis'));

        $this->getJson('/api/academic/groups?diploma_id='.$diploma->id)
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Intake 1')
            ->assertJsonPath('data.0.diploma.title', 'Data Analysis');
    }

    public function test_session_node_cannot_be_used_as_a_diploma(): void
    {
        $admin = $this->userWithRole(RoleEnum::ACADEMIC_ADMINISTRATOR);
        $diploma = AcademicNode::query()->create([
            'level' => 'diploma',
            'title' => 'Web Development',
            'status' => 'active',
        ]);
        $session = $diploma->children()->create([
            'level' => 'session',
            'title' => 'React Basics',
            'status' => 'active',
        ]);
        Sanctum::actingAs($admin, ['*']);

        $this->postJson('/api/academic/groups', [
            'name' => 'Invalid group',
            'diploma_id' => $session->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('diploma_id');
    }

    public function test_student_cannot_create_or_list_academic_groups(): void
    {
        $student = $this->userWithRole(RoleEnum::STUDENT);
        $diploma = AcademicNode::query()->create([
            'level' => 'diploma',
            'title' => 'Web Development',
            'status' => 'active',
        ]);
        Sanctum::actingAs($student, ['*']);

        $this->getJson('/api/academic/diplomas')->assertForbidden();
        $this->postJson('/api/academic/groups', [
            'name' => 'Cohort A',
            'diploma_id' => $diploma->id,
        ])->assertForbidden();
    }

    public function test_instructor_cannot_create_an_academic_group(): void
    {
        $instructor = $this->userWithRole(RoleEnum::INSTRUCTOR);
        $diploma = AcademicNode::query()->create([
            'level' => 'diploma',
            'title' => 'Web Development',
            'status' => 'active',
        ]);
        Sanctum::actingAs($instructor, ['*']);

        $this->postJson('/api/academic/groups', [
            'name' => 'Cohort A',
            'diploma_id' => $diploma->id,
        ])->assertForbidden();
    }

    public function test_academic_administrator_can_rename_a_group(): void
    {
        $admin = $this->userWithRole(RoleEnum::ACADEMIC_ADMINISTRATOR);
        $diploma = AcademicNode::query()->create([
            'level' => 'diploma',
            'title' => 'Web Development',
            'status' => 'active',
        ]);
        $group = Group::query()->create([
            'name' => 'Cohort A',
            'academic_node_id' => $diploma->id,
            'status' => 'active',
        ]);
        Group::query()->create([
            'name' => 'Cohort B',
            'academic_node_id' => $diploma->id,
            'status' => 'active',
        ]);
        Sanctum::actingAs($admin, ['*']);

        $this->patchJson("/api/academic/groups/{$group->id}", [
            'name' => 'Cohort C',
        ])
            ->assertOk()
            ->assertJsonPath('data.name', 'Cohort C');

        $this->patchJson("/api/academic/groups/{$group->id}", [
            'name' => 'cohort b',
        ])->assertUnprocessable()->assertJsonValidationErrors('name');
    }

    public function test_academic_administrator_can_toggle_and_delete_a_group(): void
    {
        $admin = $this->userWithRole(RoleEnum::ACADEMIC_ADMINISTRATOR);
        $diploma = AcademicNode::query()->create([
            'level' => 'diploma',
            'title' => 'Web Development',
            'status' => 'active',
        ]);
        $group = Group::query()->create([
            'name' => 'Cohort A',
            'academic_node_id' => $diploma->id,
            'status' => 'active',
        ]);
        Sanctum::actingAs($admin, ['*']);

        $this->patchJson("/api/academic/groups/{$group->id}", ['status' => 'upcoming'])
            ->assertStatus(422)
            ->assertJsonPath('message', Group::LOCKED_STATUS_MESSAGE);

        $this->patchJson("/api/academic/groups/{$group->id}", ['status' => 'end'])
            ->assertOk()
            ->assertJsonPath('data.status', 'end');

        $this->staffGroup($group);

        $this->patchJson("/api/academic/groups/{$group->id}", ['status' => 'active'])
            ->assertStatus(422)
            ->assertJsonPath('message', Group::ENDED_STATUS_MESSAGE);

        $this->deleteJson("/api/academic/groups/{$group->id}")
            ->assertOk()
            ->assertJsonPath('data.deleted', true);

        $this->assertDatabaseMissing('groups', ['id' => $group->id]);
    }

    private function staffGroup(Group $group): void
    {
        $instructor = $this->userWithRole(RoleEnum::INSTRUCTOR);
        AcademicScopeAssignment::query()->create([
            'user_id' => $instructor->id,
            'diploma_node_id' => $group->academic_node_id,
            'group_id' => $group->id,
        ]);

        foreach (range(1, 2) as $ignored) {
            $studentUser = $this->userWithRole(RoleEnum::STUDENT);
            $student = $studentUser->ensureStudentProfile();
            AcademicScopeAssignment::query()->create([
                'user_id' => $studentUser->id,
                'diploma_node_id' => $group->academic_node_id,
                'group_id' => $group->id,
            ]);
            Enrollment::query()->create([
                'student_id' => $student->id,
                'group_id' => $group->id,
                'status' => 'active',
                'enrolled_at' => now(),
            ]);
        }
    }

    private function userWithRole(RoleEnum $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role->value);

        return $user;
    }
}
