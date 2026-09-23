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
use Illuminate\Support\Facades\Http;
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
        Http::fake(['*' => Http::response(['indexed' => 1], 200)]);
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
            ->assertJsonPath('data.group_id', $group->id)
            ->assertJsonPath('data.status', 'Indexed');

        $this->assertNotNull(LearningMaterial::query()->value('reviewed_at'));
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
            ->assertCreated()
            ->assertJsonPath('data.status', 'Indexed');

        $this->assertDatabaseHas('learning_materials', [
            'diploma_node_id' => $diploma->id,
            'session_node_id' => $session->id,
            'status' => 'indexed',
        ]);

        Http::assertSent(function ($request) {
            $data = collect($request->data())->mapWithKeys(fn ($part) => [$part['name'] => $part['contents']]);

            return str_contains($request->url(), '/ingest/upload')
                && $data['module_id'] === '2'
                && $data['module_name'] === 'Course 2'
                && $data['session_name'] === 'Session 4';
        });
    }

    public function test_upload_without_an_active_group_is_rejected(): void
    {
        foreach ([RoleEnum::ACADEMIC_ADMINISTRATOR, RoleEnum::INSTRUCTOR] as $role) {
            $user = $this->userWithRole($role);
            $diploma = AcademicNode::query()->create(['level' => 'diploma', 'title' => 'Full Stack', 'status' => 'active']);
            $session = $diploma->children()->create(['level' => 'session', 'title' => 'Session 1', 'status' => 'active']);
            $upcoming = Group::query()->create(['name' => 'Cohort Upcoming', 'academic_node_id' => $diploma->id, 'status' => 'upcoming']);
            if ($role === RoleEnum::INSTRUCTOR) {
                \App\Models\AcademicScopeAssignment::query()->create([
                    'user_id' => $user->id,
                    'diploma_node_id' => $diploma->id,
                    'group_id' => $upcoming->id,
                ]);
            }

            $this->actingAs($user, 'sanctum')
                ->post('/api/materials', [
                    'file' => UploadedFile::fake()->create('lesson.pdf', 100, 'application/pdf'),
                    'diploma_node_id' => $diploma->id,
                    'session_node_id' => $session->id,
                    'group_id' => $upcoming->id,
                ], ['Accept' => 'application/json'])
                ->assertStatus(422)
                ->assertJsonFragment(['Materials can only be uploaded to an Active group. The group needs 1 instructor and 2 students first.']);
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
        \App\Models\AcademicScopeAssignment::query()->create([
            'user_id' => $instructor->id,
            'diploma_node_id' => $diploma->id,
            'group_id' => $groupA->id,
        ]);
        \App\Models\AcademicScopeAssignment::query()->create([
            'user_id' => $instructor->id,
            'diploma_node_id' => $diploma->id,
            'group_id' => $groupB->id,
        ]);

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

        // The AI service is not called until a moderator approves the upload.
        Http::assertNothingSent();
    }

    public function test_instructor_upload_stays_pending_until_approved(): void
    {
        $instructor = $this->userWithRole(RoleEnum::INSTRUCTOR);
        $diploma = AcademicNode::query()->create(['level' => 'diploma', 'title' => 'Full Stack', 'status' => 'active']);
        $session = $diploma->children()->create(['level' => 'session', 'title' => 'Session 1', 'status' => 'active']);
        $group = Group::query()->create(['name' => 'Cohort A', 'academic_node_id' => $diploma->id, 'status' => 'active']);
        \App\Models\AcademicScopeAssignment::query()->create([
            'user_id' => $instructor->id,
            'diploma_node_id' => $diploma->id,
            'group_id' => $group->id,
        ]);

        $this->actingAs($instructor, 'sanctum')
            ->post('/api/materials', [
                'file' => UploadedFile::fake()->create('lesson.pdf', 100, 'application/pdf'),
                'diploma_node_id' => $diploma->id,
                'session_node_id' => $session->id,
                'group_id' => $group->id,
            ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.status', 'Processing')
            ->assertJsonPath('data.reviewed_at', null);

        Http::assertNothingSent();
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

    public function test_unassigned_instructor_cannot_upload_material(): void
    {
        $instructor = $this->userWithRole(RoleEnum::INSTRUCTOR);
        $diploma = AcademicNode::query()->create(['level' => 'diploma', 'title' => 'Full Stack', 'status' => 'active']);
        $session = $diploma->children()->create(['level' => 'session', 'title' => 'Session 1', 'status' => 'active']);

        $this->actingAs($instructor, 'sanctum')
            ->post('/api/materials', [
                'file' => UploadedFile::fake()->create('lesson.pdf', 100, 'application/pdf'),
                'diploma_node_id' => $diploma->id,
                'session_node_id' => $session->id,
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

    private function assertUploadAccepts(string $filename, string $mime): void
    {
        $administrator = $this->userWithRole(RoleEnum::ACADEMIC_ADMINISTRATOR);
        [$diploma, $session, $group] = $this->academicFixture();

        $this->actingAs($administrator, 'sanctum')
            ->post('/api/materials', [
                'file' => UploadedFile::fake()->create($filename, 100, $mime),
                'diploma_node_id' => $diploma->id,
                'session_node_id' => $session->id,
                'group_id' => $group->id,
            ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.original_name', $filename);
    }

    private function assertUploadRejects(string $filename, string $mime): void
    {
        $administrator = $this->userWithRole(RoleEnum::ACADEMIC_ADMINISTRATOR);
        [$diploma, $session, $group] = $this->academicFixture();

        $this->actingAs($administrator, 'sanctum')
            ->post('/api/materials', [
                'file' => UploadedFile::fake()->create($filename, 100, $mime),
                'diploma_node_id' => $diploma->id,
                'session_node_id' => $session->id,
                'group_id' => $group->id,
            ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['file']);
    }

    public function test_upload_accepts_pdf(): void
    {
        $this->assertUploadAccepts('lesson.pdf', 'application/pdf');
    }

    public function test_upload_accepts_docx(): void
    {
        $this->assertUploadAccepts('lesson.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document');
    }

    public function test_upload_accepts_pptx(): void
    {
        $this->assertUploadAccepts('lesson.pptx', 'application/vnd.openxmlformats-officedocument.presentationml.presentation');
    }

    public function test_upload_accepts_xlsx(): void
    {
        $this->assertUploadAccepts('lesson.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    }

    public function test_upload_accepts_txt(): void
    {
        $this->assertUploadAccepts('lesson.txt', 'text/plain');
    }

    public function test_upload_accepts_md(): void
    {
        $this->assertUploadAccepts('lesson.md', 'text/markdown');
    }

    public function test_upload_rejects_doc(): void
    {
        $this->assertUploadRejects('lesson.doc', 'application/msword');
    }

    public function test_upload_rejects_ppt(): void
    {
        $this->assertUploadRejects('lesson.ppt', 'application/vnd.ms-powerpoint');
    }

    public function test_upload_rejects_xls(): void
    {
        $this->assertUploadRejects('lesson.xls', 'application/vnd.ms-excel');
    }

    public function test_upload_rejects_csv(): void
    {
        $this->assertUploadRejects('lesson.csv', 'text/csv');
    }

    public function test_upload_rejects_ipynb(): void
    {
        $this->assertUploadRejects('lesson.ipynb', 'application/json');
    }

    public function test_upload_rejects_an_arbitrary_unsupported_extension(): void
    {
        $this->assertUploadRejects('lesson.zip', 'application/zip');
    }

    public function test_replace_file_accepts_a_supported_format(): void
    {
        $administrator = $this->userWithRole(RoleEnum::ACADEMIC_ADMINISTRATOR);
        $material = $this->academicMaterialFor($administrator, 'lesson.pdf');

        $this->actingAs($administrator, 'sanctum')
            ->patch("/api/materials/{$material->id}", [
                // EditMaterialForm.jsx always submits name/diploma/session/group
                // alongside an optional replacement file — mirrored here rather
                // than sending `file` in isolation.
                'name' => $material->name,
                'file' => UploadedFile::fake()->create('replacement.docx', 100, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'),
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.original_name', 'replacement.docx');
    }

    public function test_replace_file_rejects_a_legacy_unsupported_format(): void
    {
        $administrator = $this->userWithRole(RoleEnum::ACADEMIC_ADMINISTRATOR);
        $material = $this->academicMaterialFor($administrator, 'lesson.pdf');

        $this->actingAs($administrator, 'sanctum')
            ->patch("/api/materials/{$material->id}", [
                'name' => $material->name,
                'file' => UploadedFile::fake()->create('replacement.ipynb', 100, 'application/json'),
            ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['file']);

        $this->assertDatabaseHas('learning_materials', [
            'id' => $material->id,
            'original_name' => 'lesson.pdf',
        ]);
    }

    public function test_metadata_only_update_of_a_legacy_format_material_remains_allowed(): void
    {
        $administrator = $this->userWithRole(RoleEnum::ACADEMIC_ADMINISTRATOR);
        $material = $this->academicMaterialFor($administrator, 'notebook.ipynb');

        $this->actingAs($administrator, 'sanctum')
            ->patchJson("/api/materials/{$material->id}", ['name' => 'Renamed notebook'])
            ->assertOk()
            ->assertJsonPath('data.name', 'Renamed notebook')
            ->assertJsonPath('data.original_name', 'notebook.ipynb');
    }

    public function test_a_legacy_format_material_can_still_be_downloaded(): void
    {
        $administrator = $this->userWithRole(RoleEnum::ACADEMIC_ADMINISTRATOR);
        $material = $this->academicMaterialFor($administrator, 'notebook.ipynb');

        $this->actingAs($administrator, 'sanctum')
            ->get("/api/materials/{$material->id}/download")
            ->assertOk();
    }

    public function test_a_legacy_format_material_can_still_be_deleted(): void
    {
        $administrator = $this->userWithRole(RoleEnum::ACADEMIC_ADMINISTRATOR);
        $material = $this->academicMaterialFor($administrator, 'notebook.ipynb');

        $this->actingAs($administrator, 'sanctum')
            ->deleteJson("/api/materials/{$material->id}")
            ->assertOk();

        $this->assertDatabaseMissing('learning_materials', ['id' => $material->id]);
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
        \Illuminate\Support\Facades\Http::fake(['*' => \Illuminate\Support\Facades\Http::response(['indexed' => 1], 200)]);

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

        \Illuminate\Support\Facades\Http::assertSent(fn ($request) => str_contains($request->url(), '/ingest/upload'));
    }

    public function test_content_reviewer_can_approve_material(): void
    {
        \Illuminate\Support\Facades\Http::fake(['*' => \Illuminate\Support\Facades\Http::response(['indexed' => 1], 200)]);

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
        \Illuminate\Support\Facades\Http::fake(['*' => \Illuminate\Support\Facades\Http::response(['indexed' => 1], 200)]);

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

        \Illuminate\Support\Facades\Http::assertNothingSent();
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

    // ==================== Material Management: multi-select + bulk delete ====================

    public function test_academic_administrator_can_bulk_delete_multiple_materials(): void
    {
        $instructor = $this->userWithRole(RoleEnum::INSTRUCTOR);
        $administrator = $this->userWithRole(RoleEnum::ACADEMIC_ADMINISTRATOR);
        $materialA = $this->materialFor($instructor);
        $materialB = $this->materialFor($instructor);

        $response = $this->actingAs($administrator, 'sanctum')
            ->postJson('/api/materials/bulk-delete', ['material_ids' => [$materialA->id, $materialB->id]])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Learning materials deleted successfully')
            ->assertJsonPath('data.count', 2);

        $this->assertEqualsCanonicalizing([$materialA->id, $materialB->id], $response->json('data.deleted_ids'));
        $this->assertDatabaseMissing('learning_materials', ['id' => $materialA->id]);
        $this->assertDatabaseMissing('learning_materials', ['id' => $materialB->id]);
    }

    public function test_content_reviewer_can_bulk_delete_multiple_materials(): void
    {
        $instructor = $this->userWithRole(RoleEnum::INSTRUCTOR);
        $reviewer = $this->userWithRole(RoleEnum::CONTENT_REVIEWER);
        $materialA = $this->materialFor($instructor);
        $materialB = $this->materialFor($instructor);

        $this->actingAs($reviewer, 'sanctum')
            ->postJson('/api/materials/bulk-delete', ['material_ids' => [$materialA->id, $materialB->id]])
            ->assertOk()
            ->assertJsonPath('data.count', 2);

        $this->assertDatabaseMissing('learning_materials', ['id' => $materialA->id]);
        $this->assertDatabaseMissing('learning_materials', ['id' => $materialB->id]);
    }

    public function test_instructor_cannot_bulk_delete_materials(): void
    {
        $instructor = $this->userWithRole(RoleEnum::INSTRUCTOR);
        $material = $this->materialFor($instructor);

        $this->actingAs($instructor, 'sanctum')
            ->postJson('/api/materials/bulk-delete', ['material_ids' => [$material->id]])
            ->assertForbidden();

        $this->assertDatabaseHas('learning_materials', ['id' => $material->id]);
    }

    public function test_system_administrator_cannot_bulk_delete_materials(): void
    {
        $instructor = $this->userWithRole(RoleEnum::INSTRUCTOR);
        $administrator = $this->userWithRole(RoleEnum::SYSTEM_ADMINISTRATOR);
        $material = $this->materialFor($instructor);

        $this->actingAs($administrator, 'sanctum')
            ->postJson('/api/materials/bulk-delete', ['material_ids' => [$material->id]])
            ->assertForbidden();

        $this->assertDatabaseHas('learning_materials', ['id' => $material->id]);
    }

    public function test_bulk_delete_removes_storage_files(): void
    {
        $instructor = $this->userWithRole(RoleEnum::INSTRUCTOR);
        $administrator = $this->userWithRole(RoleEnum::ACADEMIC_ADMINISTRATOR);
        $materialA = $this->materialFor($instructor);
        $materialB = $this->materialFor($instructor);

        $this->actingAs($administrator, 'sanctum')
            ->postJson('/api/materials/bulk-delete', ['material_ids' => [$materialA->id, $materialB->id]])
            ->assertOk();

        Storage::disk('local')->assertMissing($materialA->path);
        Storage::disk('local')->assertMissing($materialB->path);
    }

    /**
     * Proves LearningMaterialPolicy::delete()/deleteAny() is genuinely
     * instance-independent (a pure role check, never scoped to who uploaded
     * a given material) — a moderator can bulk-delete materials uploaded by
     * two different instructors in one request. This is also why "mixed
     * authorized/unauthorized materials" cannot occur for this action: the
     * permission never varies per selected material.
     */
    public function test_moderator_can_bulk_delete_materials_uploaded_by_different_instructors(): void
    {
        $instructorA = $this->userWithRole(RoleEnum::INSTRUCTOR);
        $instructorB = $this->userWithRole(RoleEnum::INSTRUCTOR);
        $reviewer = $this->userWithRole(RoleEnum::CONTENT_REVIEWER);
        $materialA = $this->materialFor($instructorA);
        $materialB = $this->materialFor($instructorB);

        $this->actingAs($reviewer, 'sanctum')
            ->postJson('/api/materials/bulk-delete', ['material_ids' => [$materialA->id, $materialB->id]])
            ->assertOk()
            ->assertJsonPath('data.count', 2);

        $this->assertDatabaseMissing('learning_materials', ['id' => $materialA->id]);
        $this->assertDatabaseMissing('learning_materials', ['id' => $materialB->id]);
    }

    public function test_bulk_delete_rejects_duplicate_ids(): void
    {
        $instructor = $this->userWithRole(RoleEnum::INSTRUCTOR);
        $administrator = $this->userWithRole(RoleEnum::ACADEMIC_ADMINISTRATOR);
        $material = $this->materialFor($instructor);

        $this->actingAs($administrator, 'sanctum')
            ->postJson('/api/materials/bulk-delete', ['material_ids' => [$material->id, $material->id]])
            ->assertStatus(422);

        $this->assertDatabaseHas('learning_materials', ['id' => $material->id]);
    }

    public function test_bulk_delete_rejects_the_whole_request_when_one_id_does_not_exist(): void
    {
        $instructor = $this->userWithRole(RoleEnum::INSTRUCTOR);
        $administrator = $this->userWithRole(RoleEnum::ACADEMIC_ADMINISTRATOR);
        $material = $this->materialFor($instructor);
        $nonExistentId = $material->id + 999999;

        $this->actingAs($administrator, 'sanctum')
            ->postJson('/api/materials/bulk-delete', ['material_ids' => [$material->id, $nonExistentId]])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['material_ids.1']);
    }

    public function test_bulk_delete_leaves_valid_materials_intact_when_one_id_is_invalid(): void
    {
        $instructor = $this->userWithRole(RoleEnum::INSTRUCTOR);
        $administrator = $this->userWithRole(RoleEnum::ACADEMIC_ADMINISTRATOR);
        $material = $this->materialFor($instructor);
        $nonExistentId = $material->id + 999999;

        $this->actingAs($administrator, 'sanctum')
            ->postJson('/api/materials/bulk-delete', ['material_ids' => [$material->id, $nonExistentId]])
            ->assertStatus(422);

        // No partial delete: the one genuinely valid material must survive.
        $this->assertDatabaseHas('learning_materials', ['id' => $material->id]);
    }

    private function userWithRole(RoleEnum $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role->value);

        return $user;
    }

    /** @return array{0: AcademicNode, 1: AcademicNode, 2: Group} */
    private function academicFixture(): array
    {
        $diploma = AcademicNode::query()->create(['level' => 'diploma', 'title' => 'Web Development', 'status' => 'active']);
        $session = $diploma->children()->create(['level' => 'session', 'title' => 'React Basics', 'status' => 'active']);
        $group = Group::query()->create(['name' => 'Cohort A', 'academic_node_id' => $diploma->id, 'status' => 'active']);

        return [$diploma, $session, $group];
    }

    /**
     * A material with full diploma/session/group context already attached —
     * required for update()/UpdateLearningMaterialRequest tests, since
     * academicContext() falls back to the material's own stored ids when the
     * request omits them, and requires at least one of the two to resolve.
     */
    private function academicMaterialFor(User $uploader, string $filename): LearningMaterial
    {
        [$diploma, $session, $group] = $this->academicFixture();

        $file = UploadedFile::fake()->create($filename, 100, 'application/octet-stream');
        $path = $file->store('learning-materials', 'local');

        return LearningMaterial::create([
            'uploaded_by' => $uploader->id,
            'name' => $filename,
            'original_name' => $filename,
            'disk' => 'local',
            'path' => $path,
            'mime_type' => 'application/octet-stream',
            'size_bytes' => 102400,
            'diploma_node_id' => $diploma->id,
            'session_node_id' => $session->id,
            'group_id' => $group->id,
            'diploma' => $diploma->title,
            'session' => $session->title,
            'status' => 'indexed',
        ]);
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
