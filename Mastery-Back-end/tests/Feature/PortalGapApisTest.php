<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Models\AcademicNode;
use App\Models\ChatMessage;
use App\Models\Enrollment;
use App\Models\Group;
use App\Models\MasteryScore;
use App\Models\Student;
use App\Models\Submission;
use App\Models\Topic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PortalGapApisTest extends TestCase
{
    use RefreshDatabase;

    public function test_system_admin_can_list_users_and_update_role(): void
    {
        $admin = $this->userWithRole(RoleEnum::SYSTEM_ADMINISTRATOR);
        $target = $this->userWithRole(RoleEnum::INSTRUCTOR);
        Sanctum::actingAs($admin, ['*']);

        $this->getJson('/api/admin/users?role='.urlencode(RoleEnum::INSTRUCTOR->value))
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->putJson("/api/admin/users/{$target->id}/role", [
            'role' => RoleEnum::CONTENT_REVIEWER->value,
        ])->assertOk()
            ->assertJsonPath('data.roles.0', RoleEnum::CONTENT_REVIEWER->value);
    }

    public function test_system_health_reports_service_status_for_admins(): void
    {
        $admin = $this->userWithRole(RoleEnum::SYSTEM_ADMINISTRATOR);
        Sanctum::actingAs($admin, ['*']);

        $this->getJson('/api/system/health')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure(['data' => ['items' => [['id', 'name', 'status', 'detail']]]])
            ->assertJsonPath('data.items.0.id', 'database');
    }

    public function test_system_health_is_forbidden_for_non_admins(): void
    {
        Sanctum::actingAs($this->userWithRole(RoleEnum::INSTRUCTOR), ['*']);

        $this->getJson('/api/system/health')->assertForbidden();
    }

    public function test_academic_admin_can_list_users_via_academic_alias(): void
    {
        $admin = $this->userWithRole(RoleEnum::ACADEMIC_ADMINISTRATOR);
        $this->userWithRole(RoleEnum::STUDENT);
        Sanctum::actingAs($admin, ['*']);

        $this->getJson('/api/academic/users')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure(['data' => ['items', 'meta']]);
    }

    public function test_revision_plan_is_generated_from_low_mastery_scores(): void
    {
        $user = $this->userWithRole(RoleEnum::STUDENT);
        $student = $user->ensureStudentProfile();
        $topic = Topic::query()->create(['name' => 'Weak Joins']);
        MasteryScore::query()->create([
            'student_id' => $student->id,
            'topic_id' => $topic->id,
            'score' => 32,
            'confidence' => 0.4,
            'evidence_count' => 2,
            'calculated_at' => now(),
        ]);

        Sanctum::actingAs($user, ['*']);

        $this->getJson('/api/student/revision-plan')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.items.0.topic.name', 'Weak Joins');
    }

    public function test_instructor_can_create_assignment_and_grade_submission(): void
    {
        $instructor = $this->userWithRole(RoleEnum::INSTRUCTOR);
        $studentUser = $this->userWithRole(RoleEnum::STUDENT);
        $student = $studentUser->ensureStudentProfile();
        $node = AcademicNode::query()->create([
            'level' => 'diploma',
            'title' => 'Data Analysis Diploma',
            'status' => 'active',
        ]);
        $group = Group::query()->create([
            'name' => 'Cohort A',
            'status' => 'active',
            'academic_node_id' => $node->id,
        ]);
        Enrollment::query()->create([
            'student_id' => $student->id,
            'group_id' => $group->id,
            'status' => 'active',
            'enrolled_at' => now(),
        ]);

        Sanctum::actingAs($instructor, ['*']);
        $created = $this->postJson('/api/instructor/assignments', [
            'title' => 'SQL Homework',
            'status' => 'published',
            'academic_node_id' => $node->id,
            'group_ids' => [$group->id],
        ])->assertCreated();

        $assignmentId = $created->json('data.id');
        $this->assertNotNull($assignmentId);

        Sanctum::actingAs($studentUser, ['*']);
        $this->getJson('/api/student/assignments')
            ->assertOk()
            ->assertJsonPath('data.0.id', $assignmentId);

        $this->postJson("/api/student/assignments/{$assignmentId}/submit", [
            'content' => 'https://drive.example/homework.pdf',
        ])->assertCreated();

        $submissionId = Submission::query()->where('assignment_id', $assignmentId)->value('id');

        Sanctum::actingAs($instructor, ['*']);
        $this->getJson("/api/instructor/assignments/{$assignmentId}/submissions")
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->postJson("/api/instructor/submissions/{$submissionId}/grade", [
            'grade' => 88.5,
            'feedback' => 'Solid work.',
        ])->assertOk()
            ->assertJsonPath('data.status', 'graded');

        $this->assertDatabaseHas('submissions', [
            'id' => $submissionId,
            'status' => 'graded',
        ]);
    }

    public function test_smart_group_requires_at_least_two_students_to_create(): void
    {
        $admin = $this->userWithRole(RoleEnum::ACADEMIC_ADMINISTRATOR);
        $one = $this->userWithRole(RoleEnum::STUDENT)->ensureStudentProfile();
        Sanctum::actingAs($admin, ['*']);

        $this->postJson('/api/instructor/smart-groups', [
            'name' => 'Too small',
            'students' => [$one->id],
        ])->assertStatus(422)->assertJsonValidationErrors(['students']);
    }

    public function test_smart_group_manual_membership_add_and_remove(): void
    {
        $admin = $this->userWithRole(RoleEnum::ACADEMIC_ADMINISTRATOR);
        $a = $this->userWithRole(RoleEnum::STUDENT)->ensureStudentProfile();
        $b = $this->userWithRole(RoleEnum::STUDENT)->ensureStudentProfile();
        $c = $this->userWithRole(RoleEnum::STUDENT)->ensureStudentProfile();
        Sanctum::actingAs($admin, ['*']);

        $groupId = $this->postJson('/api/instructor/smart-groups', [
            'name' => 'Lab Group',
            'purpose' => 'Weekly lab',
            'students' => [$a->id, $b->id],
        ])->assertCreated()
            ->assertJsonPath('data.members_count', 2)
            ->json('data.id');

        $this->postJson("/api/instructor/smart-groups/{$groupId}/members", [
            'student_id' => $c->id,
            'action' => 'add',
        ])->assertOk()->assertJsonPath('data.members_count', 3);

        $this->postJson("/api/instructor/smart-groups/{$groupId}/members", [
            'student_id' => $c->id,
            'action' => 'remove',
        ])->assertOk()->assertJsonPath('data.members_count', 2);

        // Cannot drop below the two-student minimum.
        $this->postJson("/api/instructor/smart-groups/{$groupId}/members", [
            'student_id' => $a->id,
            'action' => 'remove',
        ])->assertStatus(422);
    }

    public function test_instructor_can_edit_and_delete_a_pending_smart_group(): void
    {
        $admin = $this->userWithRole(RoleEnum::ACADEMIC_ADMINISTRATOR);
        $a = $this->userWithRole(RoleEnum::STUDENT)->ensureStudentProfile();
        $b = $this->userWithRole(RoleEnum::STUDENT)->ensureStudentProfile();
        $topic = Topic::query()->create(['crm_external_id' => 'TOP-EDIT', 'name' => 'Edit Topic', 'is_active' => true]);
        Sanctum::actingAs($admin, ['*']);

        $groupId = $this->postJson('/api/instructor/smart-groups', [
            'name' => 'Before',
            'students' => [$a->id, $b->id],
        ])->assertCreated()->json('data.id');

        $this->patchJson("/api/instructor/smart-groups/{$groupId}", [
            'name' => 'After',
            'topic_id' => $topic->id,
            'purpose' => 'updated reason',
        ])->assertOk()
            ->assertJsonPath('data.name', 'After')
            ->assertJsonPath('data.focus_topic.id', $topic->id);

        $this->deleteJson("/api/instructor/smart-groups/{$groupId}")->assertOk();
        $this->assertDatabaseMissing('mastery_groups', ['id' => $groupId]);
    }

    public function test_instructor_cannot_edit_or_delete_an_approved_smart_group(): void
    {
        $admin = $this->userWithRole(RoleEnum::ACADEMIC_ADMINISTRATOR);
        $a = $this->userWithRole(RoleEnum::STUDENT)->ensureStudentProfile();
        $b = $this->userWithRole(RoleEnum::STUDENT)->ensureStudentProfile();
        Sanctum::actingAs($admin, ['*']);

        $groupId = $this->postJson('/api/instructor/smart-groups', [
            'name' => 'Locked',
            'students' => [$a->id, $b->id],
        ])->assertCreated()->json('data.id');

        $this->postJson("/api/academic/smart-groups/{$groupId}/review", ['decision' => 'approve'])->assertOk();

        $this->patchJson("/api/instructor/smart-groups/{$groupId}", ['name' => 'Nope'])->assertStatus(422);
        $this->deleteJson("/api/instructor/smart-groups/{$groupId}")->assertStatus(422);
        $this->assertDatabaseHas('mastery_groups', ['id' => $groupId, 'name' => 'Locked']);
    }

    public function test_academic_admin_can_edit_or_delete_a_pending_smart_group_only(): void
    {
        $admin = $this->userWithRole(RoleEnum::ACADEMIC_ADMINISTRATOR);
        $a = $this->userWithRole(RoleEnum::STUDENT)->ensureStudentProfile();
        $b = $this->userWithRole(RoleEnum::STUDENT)->ensureStudentProfile();
        Sanctum::actingAs($admin, ['*']);

        $groupId = $this->postJson('/api/instructor/smart-groups', [
            'name' => 'Academic editable',
            'students' => [$a->id, $b->id],
        ])->assertCreated()->json('data.id');

        $this->patchJson("/api/academic/smart-groups/{$groupId}", [
            'name' => 'Reviewed wording',
            'purpose' => 'Academic clarification',
        ])->assertOk()->assertJsonPath('data.name', 'Reviewed wording');

        $this->deleteJson("/api/academic/smart-groups/{$groupId}")->assertOk();
        $this->assertDatabaseMissing('mastery_groups', ['id' => $groupId]);

        $groupId = $this->postJson('/api/instructor/smart-groups', [
            'name' => 'Locked after approval',
            'students' => [$a->id, $b->id],
        ])->assertCreated()->json('data.id');
        $this->postJson("/api/academic/smart-groups/{$groupId}/review", ['decision' => 'approve'])->assertOk();

        $this->patchJson("/api/academic/smart-groups/{$groupId}", ['name' => 'No change'])->assertStatus(422);
        $this->deleteJson("/api/academic/smart-groups/{$groupId}")->assertStatus(422);
    }

    public function test_rejection_note_is_returned_to_the_group_owner(): void
    {
        $admin = $this->userWithRole(RoleEnum::ACADEMIC_ADMINISTRATOR);
        $a = $this->userWithRole(RoleEnum::STUDENT)->ensureStudentProfile();
        $b = $this->userWithRole(RoleEnum::STUDENT)->ensureStudentProfile();
        Sanctum::actingAs($admin, ['*']);

        $groupId = $this->postJson('/api/instructor/smart-groups', [
            'name' => 'Rejectable',
            'students' => [$a->id, $b->id],
        ])->assertCreated()->json('data.id');

        $this->postJson("/api/academic/smart-groups/{$groupId}/review", [
            'decision' => 'reject',
            'note' => 'Needs a clearer topic focus.',
        ])->assertOk();

        $this->getJson('/api/instructor/smart-groups')
            ->assertOk()
            ->assertJsonPath('data.items.0.status', 'rejected')
            ->assertJsonPath('data.items.0.review.note', 'Needs a clearer topic focus.');
    }

    public function test_smart_group_roster_locked_after_approval(): void
    {
        $admin = $this->userWithRole(RoleEnum::ACADEMIC_ADMINISTRATOR);
        $a = $this->userWithRole(RoleEnum::STUDENT)->ensureStudentProfile();
        $b = $this->userWithRole(RoleEnum::STUDENT)->ensureStudentProfile();
        $c = $this->userWithRole(RoleEnum::STUDENT)->ensureStudentProfile();
        Sanctum::actingAs($admin, ['*']);

        $groupId = $this->postJson('/api/instructor/smart-groups', [
            'name' => 'Locked Group',
            'students' => [$a->id, $b->id],
        ])->assertCreated()->json('data.id');

        $this->postJson("/api/academic/smart-groups/{$groupId}/review", ['decision' => 'approve'])->assertOk();

        $this->postJson("/api/instructor/smart-groups/{$groupId}/members", [
            'student_id' => $c->id,
            'action' => 'add',
        ])->assertStatus(422);
    }

    public function test_chat_history_returns_persisted_messages(): void
    {
        $user = $this->userWithRole(RoleEnum::STUDENT);
        $student = $user->ensureStudentProfile();
        ChatMessage::query()->create([
            'student_id' => $student->id,
            'role' => 'user',
            'content' => 'Hello tutor',
        ]);

        Sanctum::actingAs($user, ['*']);
        $this->getJson('/api/chat/history')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.items.0.content', 'Hello tutor');
    }

    public function test_admin_can_import_valid_csv_rows_and_skip_invalid_ones(): void
    {
        $admin = $this->userWithRole(RoleEnum::SYSTEM_ADMINISTRATOR);
        Sanctum::actingAs($admin, ['*']);

        $csv = UploadedFile::fake()->createWithContent(
            'users.csv',
            "name,email,role,status\nImported User,import.user@example.com,student,active\nBad Row,not-an-email,student,active\n"
        );

        $this->post('/api/admin/users/import', ['file' => $csv], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.imported_count', 1)
            ->assertJsonPath('data.skipped_count', 1)
            ->assertJsonPath('data.items.0.email', 'import.user@example.com');

        $this->assertDatabaseHas('users', ['email' => 'import.user@example.com']);
    }

    public function test_student_cannot_import_users_csv(): void
    {
        $student = $this->userWithRole(RoleEnum::STUDENT);
        Sanctum::actingAs($student, ['*']);

        $csv = UploadedFile::fake()->createWithContent(
            'users.csv',
            "name,email,role\nSomeone,someone@example.com,student\n"
        );

        $this->post('/api/admin/users/import', ['file' => $csv], ['Accept' => 'application/json'])
            ->assertForbidden();
    }

    private function userWithRole(RoleEnum $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role->value);

        return $user;
    }
}
