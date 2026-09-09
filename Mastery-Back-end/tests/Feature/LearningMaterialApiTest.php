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

    public function test_upload_requires_a_diploma(): void
    {
        $administrator = $this->userWithRole(RoleEnum::ACADEMIC_ADMINISTRATOR);

        $this->actingAs($administrator, 'sanctum')
            ->post('/api/materials', [
                'file' => UploadedFile::fake()->create('lesson.pdf', 100, 'application/pdf'),
            ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['diploma_node_id'])
            ->assertJsonMissingValidationErrors(['group_id']);
    }

    public function test_course_scoped_upload_maps_the_course_to_the_ai_module(): void
    {
        \Illuminate\Support\Facades\Http::fake(['*' => \Illuminate\Support\Facades\Http::response(['indexed' => 1], 200)]);

        $administrator = $this->userWithRole(RoleEnum::ACADEMIC_ADMINISTRATOR);
        $diploma = AcademicNode::query()->create(['level' => 'diploma', 'title' => 'Full Stack', 'status' => 'active']);
        $courseOne = $diploma->children()->create(['level' => 'course', 'title' => 'Course 1', 'status' => 'active']);
        $courseTwo = $diploma->children()->create(['level' => 'course', 'title' => 'Course 2', 'status' => 'active']);
        $courseTwo->children()->create(['level' => 'session', 'title' => 'Session 3', 'status' => 'active']);
        $session = $courseTwo->children()->create(['level' => 'session', 'title' => 'Session 4', 'status' => 'active']);
        $group = Group::query()->create(['name' => 'Cohort A', 'academic_node_id' => $diploma->id, 'status' => 'active']);

        $this->actingAs($administrator, 'sanctum')
            ->post('/api/materials', [
                'file' => UploadedFile::fake()->create('lesson.pdf', 100, 'application/pdf'),
                'diploma_node_id' => $diploma->id,
                'course_node_id' => $courseTwo->id,
                'session_node_id' => $session->id,
                'group_id' => $group->id,
            ], ['Accept' => 'application/json'])
            ->assertCreated();

        $this->assertDatabaseHas('learning_materials', [
            'diploma_node_id' => $diploma->id,
            'session_node_id' => $session->id,
        ]);

        \Illuminate\Support\Facades\Http::assertSent(function ($request) {
            $data = collect($request->data())->mapWithKeys(fn ($part) => [$part['name'] => $part['contents']]);

            return str_contains($request->url(), '/ingest/upload')
                && $data['module_id'] === '2'
                && $data['module_name'] === 'Course 2'
                && $data['session_name'] === 'Session 4';
        });
    }

    public function test_upload_without_a_group_is_diploma_wide(): void
    {
        \Illuminate\Support\Facades\Http::fake(['*' => \Illuminate\Support\Facades\Http::response(['indexed' => 1], 200)]);

        foreach ([RoleEnum::ACADEMIC_ADMINISTRATOR, RoleEnum::INSTRUCTOR] as $role) {
            $user = $this->userWithRole($role);
            $diploma = AcademicNode::query()->create(['level' => 'diploma', 'title' => 'Full Stack', 'status' => 'active']);
            $session = $diploma->children()->create(['level' => 'session', 'title' => 'Session 1', 'status' => 'active']);

            $this->actingAs($user, 'sanctum')
                ->post('/api/materials', [
                    'file' => UploadedFile::fake()->create('lesson.pdf', 100, 'application/pdf'),
                    'diploma_node_id' => $diploma->id,
                    'session_node_id' => $session->id,
                ], ['Accept' => 'application/json'])
                ->assertCreated();

            $this->assertDatabaseHas('learning_materials', [
                'diploma_node_id' => $diploma->id,
                'session_node_id' => $session->id,
                'group_id' => null,
            ]);
        }
    }

    public function test_instructor_uploads_one_file_to_several_groups_at_once(): void
    {
        \Illuminate\Support\Facades\Http::fake(['*' => \Illuminate\Support\Facades\Http::response(['indexed' => 1], 200)]);

        $instructor = $this->userWithRole(RoleEnum::INSTRUCTOR);
        $diploma = AcademicNode::query()->create(['level' => 'diploma', 'title' => 'Full Stack', 'status' => 'active']);
        $session = $diploma->children()->create(['level' => 'session', 'title' => 'Session 1', 'status' => 'active']);
        $groupA = Group::query()->create(['name' => 'Cohort A', 'academic_node_id' => $diploma->id, 'status' => 'active']);
        $groupB = Group::query()->create(['name' => 'Cohort B', 'academic_node_id' => $diploma->id, 'status' => 'active']);

        $this->actingAs($instructor, 'sanctum')
            ->post('/api/materials', [
                'file' => UploadedFile::fake()->create('lesson.pdf', 100, 'application/pdf'),
                'diploma_node_id' => $diploma->id,
                'session_node_id' => $session->id,
                'group_ids' => [$groupA->id, $groupB->id],
            ], ['Accept' => 'application/json'])
            ->assertCreated();

        $rows = LearningMaterial::query()->get();
        $this->assertCount(2, $rows);
        $this->assertEqualsCanonicalizing([$groupA->id, $groupB->id], $rows->pluck('group_id')->all());
        // Each row keeps its own stored copy.
        $this->assertCount(2, $rows->pluck('path')->unique());

        // The AI service is only told once, regardless of group fan-out.
        \Illuminate\Support\Facades\Http::assertSentCount(1);
    }

    public function test_scoped_instructor_cannot_upload_to_another_diploma(): void
    {
        $instructor = $this->userWithRole(RoleEnum::INSTRUCTOR);
        $mine = AcademicNode::query()->create(['level' => 'diploma', 'title' => 'Full Stack', 'status' => 'active']);
        $other = AcademicNode::query()->create(['level' => 'diploma', 'title' => 'Testing', 'status' => 'active']);
        $otherSession = $other->children()->create(['level' => 'session', 'title' => 'Session 1', 'status' => 'active']);
        $myGroup = Group::query()->create(['name' => 'Cohort A', 'academic_node_id' => $mine->id, 'status' => 'active']);
        \App\Models\AcademicScopeAssignment::query()->create([
            'user_id' => $instructor->id,
            'diploma_node_id' => $mine->id,
            'group_id' => $myGroup->id,
        ]);

        $this->actingAs($instructor, 'sanctum')
            ->post('/api/materials', [
                'file' => UploadedFile::fake()->create('lesson.pdf', 100, 'application/pdf'),
                'diploma_node_id' => $other->id,
                'session_node_id' => $otherSession->id,
            ], ['Accept' => 'application/json'])
            ->assertForbidden();
    }

    public function test_course_scoped_upload_rejects_a_session_outside_the_course(): void
    {
        $administrator = $this->userWithRole(RoleEnum::ACADEMIC_ADMINISTRATOR);
        $diploma = AcademicNode::query()->create(['level' => 'diploma', 'title' => 'Full Stack', 'status' => 'active']);
        $courseOne = $diploma->children()->create(['level' => 'course', 'title' => 'Course 1', 'status' => 'active']);
        $courseTwo = $diploma->children()->create(['level' => 'course', 'title' => 'Course 2', 'status' => 'active']);
        $sessionInOne = $courseOne->children()->create(['level' => 'session', 'title' => 'Session 1', 'status' => 'active']);
        $group = Group::query()->create(['name' => 'Cohort A', 'academic_node_id' => $diploma->id, 'status' => 'active']);

        $this->actingAs($administrator, 'sanctum')
            ->post('/api/materials', [
                'file' => UploadedFile::fake()->create('lesson.pdf', 100, 'application/pdf'),
                'diploma_node_id' => $diploma->id,
                'course_node_id' => $courseTwo->id,
                'session_node_id' => $sessionInOne->id,
                'group_id' => $group->id,
            ], ['Accept' => 'application/json'])
            ->assertStatus(422);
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
