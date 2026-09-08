<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Models\AcademicNode;
use App\Models\Group;
use App\Models\LearningMaterial;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class LearningMaterialApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, RoleSeeder::class, RolePermissionSeeder::class]);
        Storage::fake('local');
    }

    public function test_academic_administrator_can_upload_learning_material(): void
    {
        $administrator = $this->userWithRole(RoleEnum::ACADEMIC_ADMINISTRATOR);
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
        $group = Group::query()->create([
            'name' => 'Cohort A',
            'academic_node_id' => $diploma->id,
            'status' => 'active',
        ]);

        $this->actingAs($administrator, 'sanctum')
            ->post('/api/materials', [
                'file' => UploadedFile::fake()->create('lesson.pdf', 100, 'application/pdf'),
                'diploma_node_id' => $diploma->id,
                'session_node_id' => $session->id,
                'group_id' => $group->id,
            ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.original_name', 'lesson.pdf')
            ->assertJsonPath('data.group_id', $group->id);
    }

    public function test_upload_requires_diploma_session_and_group(): void
    {
        $administrator = $this->userWithRole(RoleEnum::ACADEMIC_ADMINISTRATOR);

        $this->actingAs($administrator, 'sanctum')
            ->post('/api/materials', [
                'file' => UploadedFile::fake()->create('lesson.pdf', 100, 'application/pdf'),
            ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['diploma_node_id', 'session_node_id', 'group_id']);
    }

    public function test_upload_rejects_image_files(): void
    {
        $administrator = $this->userWithRole(RoleEnum::ACADEMIC_ADMINISTRATOR);
        $diploma = AcademicNode::query()->create(['level' => 'diploma', 'title' => 'Web Development', 'status' => 'active']);
        $session = $diploma->children()->create(['level' => 'session', 'title' => 'React Basics', 'status' => 'active']);
        $group = Group::query()->create(['name' => 'Cohort A', 'academic_node_id' => $diploma->id, 'status' => 'active']);

        $this->actingAs($administrator, 'sanctum')
            ->post('/api/materials', [
                'file' => UploadedFile::fake()->image('lesson.png'),
                'diploma_node_id' => $diploma->id,
                'session_node_id' => $session->id,
                'group_id' => $group->id,
            ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['file']);
    }

    public function test_upload_rejects_code_files_that_are_not_allowed(): void
    {
        $administrator = $this->userWithRole(RoleEnum::ACADEMIC_ADMINISTRATOR);
        $diploma = AcademicNode::query()->create(['level' => 'diploma', 'title' => 'Web Development', 'status' => 'active']);
        $session = $diploma->children()->create(['level' => 'session', 'title' => 'React Basics', 'status' => 'active']);
        $group = Group::query()->create(['name' => 'Cohort A', 'academic_node_id' => $diploma->id, 'status' => 'active']);

        $this->actingAs($administrator, 'sanctum')
            ->post('/api/materials', [
                'file' => UploadedFile::fake()->create('lesson.py', 100, 'text/x-python'),
                'diploma_node_id' => $diploma->id,
                'session_node_id' => $session->id,
                'group_id' => $group->id,
            ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['file']);
    }

    public function test_instructor_cannot_delete_material(): void
    {
        $instructor = $this->userWithRole(RoleEnum::INSTRUCTOR);
        $material = $this->materialFor($instructor);

        $this->actingAs($instructor, 'sanctum')
            ->deleteJson("/api/materials/{$material->id}")
            ->assertForbidden();

        $this->assertDatabaseHas('learning_materials', ['id' => $material->id]);
    }

    public function test_academic_administrator_can_delete_material(): void
    {
        $instructor = $this->userWithRole(RoleEnum::INSTRUCTOR);
        $administrator = $this->userWithRole(RoleEnum::ACADEMIC_ADMINISTRATOR);
        $material = $this->materialFor($instructor);

        $this->actingAs($administrator, 'sanctum')
            ->deleteJson("/api/materials/{$material->id}")
            ->assertOk();

        $this->assertDatabaseMissing('learning_materials', ['id' => $material->id]);
        Storage::disk('local')->assertMissing($material->path);
    }

    public function test_content_reviewer_can_delete_material(): void
    {
        $instructor = $this->userWithRole(RoleEnum::INSTRUCTOR);
        $reviewer = $this->userWithRole(RoleEnum::CONTENT_REVIEWER);
        $material = $this->materialFor($instructor);

        $this->actingAs($reviewer, 'sanctum')
            ->deleteJson("/api/materials/{$material->id}")
            ->assertOk();

        $this->assertDatabaseMissing('learning_materials', ['id' => $material->id]);
    }

    public function test_system_administrator_cannot_approve_or_delete_material(): void
    {
        $instructor = $this->userWithRole(RoleEnum::INSTRUCTOR);
        $administrator = $this->userWithRole(RoleEnum::SYSTEM_ADMINISTRATOR);
        $material = $this->materialFor($instructor);

        $this->actingAs($administrator, 'sanctum')
            ->patchJson("/api/materials/{$material->id}/processing-status", ['status' => 'indexed'])
            ->assertForbidden();

        $this->actingAs($administrator, 'sanctum')
            ->deleteJson("/api/materials/{$material->id}")
            ->assertForbidden();

        $this->assertDatabaseHas('learning_materials', [
            'id' => $material->id,
            'status' => 'processing',
        ]);
    }

    public function test_academic_administrator_can_approve_material(): void
    {
        $instructor = $this->userWithRole(RoleEnum::INSTRUCTOR);
        $administrator = $this->userWithRole(RoleEnum::ACADEMIC_ADMINISTRATOR);
        $material = $this->materialFor($instructor);

        $this->actingAs($administrator, 'sanctum')
            ->patchJson("/api/materials/{$material->id}/processing-status", ['status' => 'indexed'])
            ->assertOk()
            ->assertJsonPath('data.status', 'Indexed')
            ->assertJsonPath('data.permissions.approve', true)
            ->assertJsonPath('data.reviewer_name', $administrator->name);

        $this->assertDatabaseHas('learning_materials', [
            'id' => $material->id,
            'status' => 'indexed',
            'reviewed_by' => $administrator->id,
        ]);
    }

    public function test_content_reviewer_can_approve_material(): void
    {
        $instructor = $this->userWithRole(RoleEnum::INSTRUCTOR);
        $reviewer = $this->userWithRole(RoleEnum::CONTENT_REVIEWER);
        $material = $this->materialFor($instructor);

        $this->actingAs($reviewer, 'sanctum')
            ->patchJson("/api/materials/{$material->id}/processing-status", ['status' => 'indexed'])
            ->assertOk()
            ->assertJsonPath('data.reviewer_name', $reviewer->name);

        $this->assertDatabaseHas('learning_materials', [
            'id' => $material->id,
            'status' => 'indexed',
            'reviewed_by' => $reviewer->id,
        ]);
    }

    public function test_academic_administrator_can_reject_material(): void
    {
        $instructor = $this->userWithRole(RoleEnum::INSTRUCTOR);
        $administrator = $this->userWithRole(RoleEnum::ACADEMIC_ADMINISTRATOR);
        $material = $this->materialFor($instructor);

        $this->actingAs($administrator, 'sanctum')
            ->patchJson("/api/materials/{$material->id}/processing-status", [
                'status' => 'failed',
                'error' => 'File is incomplete.',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'Failed');

        $this->assertDatabaseHas('learning_materials', [
            'id' => $material->id,
            'status' => 'failed',
        ]);
    }

    public function test_instructor_cannot_approve_material(): void
    {
        $instructor = $this->userWithRole(RoleEnum::INSTRUCTOR);
        $material = $this->materialFor($instructor);

        $this->actingAs($instructor, 'sanctum')
            ->patchJson("/api/materials/{$material->id}/processing-status", ['status' => 'indexed'])
            ->assertForbidden();

        $this->assertDatabaseHas('learning_materials', [
            'id' => $material->id,
            'status' => 'processing',
        ]);
    }

    public function test_instructor_cannot_approve_deletion(): void
    {
        $instructor = $this->userWithRole(RoleEnum::INSTRUCTOR);
        $material = $this->materialFor($instructor);
        $material->update([
            'deletion_requested_at' => now(),
            'deletion_requested_by' => $instructor->id,
        ]);

        $this->actingAs($instructor, 'sanctum')
            ->postJson("/api/materials/{$material->id}/deletion-review", ['decision' => 'approve'])
            ->assertForbidden();

        $this->assertDatabaseHas('learning_materials', ['id' => $material->id]);
    }

    private function userWithRole(RoleEnum $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role->value);

        return $user;
    }

    private function materialFor(User $uploader): LearningMaterial
    {
        $file = UploadedFile::fake()->create('lesson.pdf', 100, 'application/pdf');
        $path = $file->store('learning-materials', 'local');

        return LearningMaterial::create([
            'uploaded_by' => $uploader->id,
            'name' => 'lesson.pdf',
            'original_name' => 'lesson.pdf',
            'disk' => 'local',
            'path' => $path,
            'mime_type' => 'application/pdf',
            'size_bytes' => 102400,
            'status' => 'processing',
        ]);
    }
}
