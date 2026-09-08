<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Models\AcademicNode;
use App\Models\Assignment;
use App\Models\Enrollment;
use App\Models\Group;
use App\Models\Topic;
use App\Models\User;
use App\Models\WorkPlacement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StudentPortalApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_student_groups_and_assignments_return_ok_for_new_student(): void
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::STUDENT->value);
        Sanctum::actingAs($user, ['*']);

        $this->getJson('/api/student/groups')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data', []);

        $this->getJson('/api/student/assignments')
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertDatabaseHas('students', ['user_id' => $user->id]);
    }

    public function test_revision_plan_index_returns_empty_array_when_none_exists(): void
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::STUDENT->value);
        Sanctum::actingAs($user, ['*']);

        $this->getJson('/api/student/revision-plan')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data', [])
            ->assertJsonPath('message', 'No revision plan is available yet');
    }

    public function test_student_can_add_a_topic_to_the_revision_plan(): void
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::STUDENT->value);
        Sanctum::actingAs($user, ['*']);

        $topic = Topic::query()->create([
            'name' => 'Weak SQL Joins',
            'is_active' => true,
        ]);

        $this->postJson('/api/student/revision-plan/items', ['topic_id' => $topic->id])
            ->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.items.0.topic_id', $topic->id);

        $this->postJson('/api/student/revision-plan/items', ['topic_id' => $topic->id])
            ->assertOk()
            ->assertJsonPath('message', 'Topic is already on your plan');
    }

    public function test_student_sees_assignment_targeted_to_their_group(): void
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::STUDENT->value);
        $student = $user->ensureStudentProfile();

        $group = Group::query()->create([
            'name' => 'Cohort A',
            'status' => 'active',
        ]);
        Enrollment::query()->create([
            'student_id' => $student->id,
            'group_id' => $group->id,
            'status' => 'active',
            'enrolled_at' => now(),
        ]);

        $assignment = Assignment::query()->create([
            'created_by' => User::factory()->create()->id,
            'title' => 'Week 1 homework',
            'status' => 'published',
        ]);
        $assignment->targets()->create([
            'target_type' => 'group',
            'target_id' => $group->id,
        ]);

        Sanctum::actingAs($user, ['*']);

        $this->getJson('/api/student/groups')
            ->assertOk()
            ->assertJsonPath('data.0.id', $group->id);

        $this->getJson('/api/student/assignments')
            ->assertOk()
            ->assertJsonPath('data.0.id', $assignment->id);
    }

    public function test_student_sees_assignment_published_on_matching_academic_node(): void
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::STUDENT->value);
        $student = $user->ensureStudentProfile();

        $group = Group::query()->create([
            'name' => 'Data Analysis Diploma',
            'status' => 'active',
        ]);
        Enrollment::query()->create([
            'student_id' => $student->id,
            'group_id' => $group->id,
            'status' => 'active',
            'enrolled_at' => now(),
        ]);

        $diploma = AcademicNode::query()->create([
            'level' => 'diploma',
            'title' => 'Data Analysis Diploma',
            'status' => 'active',
        ]);
        $creator = User::factory()->create();
        $assignment = Assignment::query()->create([
            'created_by' => $creator->id,
            'title' => 'Placed assignment',
            'status' => 'published',
        ]);
        WorkPlacement::query()->create([
            'academic_node_id' => $diploma->id,
            'work_type' => 'assignment',
            'assignment_id' => $assignment->id,
            'created_by' => $creator->id,
            'status' => 'published',
        ]);

        Sanctum::actingAs($user, ['*']);

        $this->getJson('/api/student/assignments')
            ->assertOk()
            ->assertJsonPath('data.0.id', $assignment->id);
    }
}
