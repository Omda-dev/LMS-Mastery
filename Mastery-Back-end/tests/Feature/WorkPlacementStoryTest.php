<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Models\AcademicNode;
use App\Models\Assessment;
use App\Models\Assignment;
use App\Models\AssignmentAttachment;
use App\Models\Enrollment;
use App\Models\Group;
use App\Models\User;
use App\Models\WorkPlacement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class WorkPlacementStoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_session_has_one_quiz_and_each_level_accepts_assignments(): void
    {
        $instructor = User::factory()->create();
        $instructor->assignRole(RoleEnum::INSTRUCTOR->value);

        Sanctum::actingAs($instructor, ['*']);

        [$diploma, $course, $session] = $this->structure();

        $this->postJson(
            "/api/work-placements/nodes/{$session->id}/quiz",
            ['name' => 'Session Quiz']
        )
            ->assertCreated();

        $this->postJson(
            "/api/work-placements/nodes/{$session->id}/quiz",
            ['name' => 'Second Quiz']
        )
            ->assertUnprocessable();

        foreach ([$diploma, $course, $session] as $index => $node) {
            $this->postJson(
                "/api/work-placements/nodes/{$node->id}/assignment",
                ['name' => 'Assignment ' . ($index + 1)]
            )
                ->assertCreated();
        }

        $this->assertDatabaseCount('assignments', 3);
        $this->assertDatabaseCount('work_placements', 4);
    }

    public function test_owner_can_edit_draft_and_must_close_published_work_before_deleting(): void
    {
        // ---------------------------------------------------------
        // 1. Instructor creates the work
        // ---------------------------------------------------------

        $instructor = User::factory()->create();
        $instructor->assignRole(RoleEnum::INSTRUCTOR->value);

        Sanctum::actingAs($instructor, ['*']);

        [, , $session] = $this->structure();

        $placementId = $this->postJson(
            "/api/work-placements/nodes/{$session->id}/assignment",
            ['name' => 'Old title']
        )
            ->assertCreated()
            ->json('data.assignments.0.id');

        // ---------------------------------------------------------
        // 2. Owner can edit Draft work
        // ---------------------------------------------------------

        $this->patchJson(
            "/api/work-placements/{$placementId}",
            ['name' => 'Updated title']
        )
            ->assertOk()
            ->assertJsonPath('data.name', 'Updated title');

        // ---------------------------------------------------------
        // 3. Owner submits Draft for Academic review
        // ---------------------------------------------------------

        $this->postJson(
            "/api/work-placements/{$placementId}/submit-review"
        )
            ->assertOk()
            ->assertJsonPath('data.status', 'in_review');

        // ---------------------------------------------------------
        // 4. Academic Administrator approves the work
        // ---------------------------------------------------------

        $admin = User::factory()->create();
        $admin->assignRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value);

        Sanctum::actingAs($admin, ['*']);

        $this->postJson(
            "/api/work-placements/{$placementId}/review",
            ['decision' => 'approve']
        )
            ->assertOk()
            ->assertJsonPath('data.status', 'approved');

        // ---------------------------------------------------------
        // 5. Academic Administrator publishes approved work
        // ---------------------------------------------------------

        $this->patchJson(
            "/api/work-placements/{$placementId}/status",
            ['status' => 'published']
        )
            ->assertOk()
            ->assertJsonPath('data.status', 'published');

        // ---------------------------------------------------------
        // 6. Owner cannot delete published work
        // ---------------------------------------------------------

        Sanctum::actingAs($instructor, ['*']);

        $this->deleteJson(
            "/api/work-placements/{$placementId}"
        )
            ->assertStatus(409);

        // ---------------------------------------------------------
        // 7. Academic Administrator closes published work
        // ---------------------------------------------------------

        Sanctum::actingAs($admin, ['*']);

        $this->patchJson(
            "/api/work-placements/{$placementId}/status",
            ['status' => 'closed']
        )
            ->assertOk()
            ->assertJsonPath('data.status', 'closed');

        // ---------------------------------------------------------
        // 8. Owner can delete closed work
        // ---------------------------------------------------------

        Sanctum::actingAs($instructor, ['*']);

        $this->deleteJson(
            "/api/work-placements/{$placementId}"
        )
            ->assertOk()
            ->assertJsonPath('data.deleted', true);
    }

    // ==================== MST-72 step 1: attach an EXISTING Assessment Builder session_quiz ====================

    public function test_an_existing_session_quiz_assessment_is_attached_without_creating_a_duplicate(): void
    {
        $instructor = $this->instructor();
        Sanctum::actingAs($instructor, ['*']);

        [, , $session] = $this->structure();
        $assessment = $this->sessionQuizAssessment($instructor);

        $this->postJson(
            "/api/work-placements/nodes/{$session->id}/quiz",
            ['assessment_id' => $assessment->id]
        )->assertCreated();

        // No duplicate Assessment — still exactly the one built up front.
        $this->assertDatabaseCount('assessments', 1);
        // The WorkPlacement row points at that SAME existing assessment id.
        $this->assertDatabaseHas('work_placements', [
            'academic_node_id' => $session->id,
            'work_type' => 'quiz',
            'assessment_id' => $assessment->id,
        ]);
    }

    public function test_a_second_quiz_cannot_be_attached_to_a_session_even_via_an_existing_assessment(): void
    {
        $instructor = $this->instructor();
        Sanctum::actingAs($instructor, ['*']);

        [, , $session] = $this->structure();

        $this->postJson(
            "/api/work-placements/nodes/{$session->id}/quiz",
            ['name' => 'First Quiz']
        )->assertCreated();

        $secondAssessment = $this->sessionQuizAssessment($instructor);

        $this->postJson(
            "/api/work-placements/nodes/{$session->id}/quiz",
            ['assessment_id' => $secondAssessment->id]
        )->assertUnprocessable();

        $this->assertDatabaseCount('work_placements', 1);
    }

    public function test_assignment_attachment_is_unaffected_by_the_existing_assessment_path(): void
    {
        $instructor = $this->instructor();
        Sanctum::actingAs($instructor, ['*']);

        [$diploma, , ] = $this->structure();
        $assessment = $this->sessionQuizAssessment($instructor);

        // assessment_id has no meaning on the assignment branch — sending it
        // alongside a normal name-based assignment attach must not attach,
        // move, or otherwise touch that unrelated assessment.
        $this->postJson(
            "/api/work-placements/nodes/{$diploma->id}/assignment",
            ['name' => 'Diploma capstone', 'assessment_id' => $assessment->id]
        )->assertCreated();

        $this->assertDatabaseCount('assignments', 1);
        $this->assertDatabaseMissing('work_placements', ['assessment_id' => $assessment->id]);
    }

    public function test_a_non_session_quiz_assessment_cannot_be_attached_to_a_session(): void
    {
        $instructor = $this->instructor();
        Sanctum::actingAs($instructor, ['*']);

        [, , $session] = $this->structure();
        $courseExam = $this->sessionQuizAssessment($instructor, ['type' => 'course_exam', 'title' => 'Course Exam']);

        $this->postJson(
            "/api/work-placements/nodes/{$session->id}/quiz",
            ['assessment_id' => $courseExam->id]
        )->assertUnprocessable();

        $this->assertDatabaseCount('work_placements', 0);
    }

    public function test_a_nonexistent_assessment_id_is_rejected(): void
    {
        $instructor = $this->instructor();
        Sanctum::actingAs($instructor, ['*']);

        [, , $session] = $this->structure();

        $this->postJson(
            "/api/work-placements/nodes/{$session->id}/quiz",
            ['assessment_id' => (string) Str::uuid()]
        )->assertUnprocessable();
    }

    public function test_an_instructor_cannot_attach_another_instructors_assessment(): void
    {
        $owner = $this->instructor();
        $otherInstructor = $this->instructor();
        Sanctum::actingAs($otherInstructor, ['*']);

        [, , $session] = $this->structure();
        $assessment = $this->sessionQuizAssessment($owner);

        $this->postJson(
            "/api/work-placements/nodes/{$session->id}/quiz",
            ['assessment_id' => $assessment->id]
        )->assertForbidden();

        $this->assertDatabaseCount('work_placements', 0);
    }

    public function test_an_academic_administrator_can_attach_any_instructors_assessment(): void
    {
        $owner = $this->instructor();
        $admin = User::factory()->create();
        $admin->assignRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value);
        Sanctum::actingAs($admin, ['*']);

        [, , $session] = $this->structure();
        $assessment = $this->sessionQuizAssessment($owner);

        $this->postJson(
            "/api/work-placements/nodes/{$session->id}/quiz",
            ['assessment_id' => $assessment->id]
        )->assertCreated();

        $this->assertDatabaseHas('work_placements', ['assessment_id' => $assessment->id]);
    }

    public function test_an_already_attached_assessment_cannot_be_attached_a_second_time(): void
    {
        $instructor = $this->instructor();
        Sanctum::actingAs($instructor, ['*']);

        $structureA = $this->structure();
        $structureB = $this->structure();
        $assessment = $this->sessionQuizAssessment($instructor);

        $this->postJson(
            "/api/work-placements/nodes/{$structureA[2]->id}/quiz",
            ['assessment_id' => $assessment->id]
        )->assertCreated();

        $this->postJson(
            "/api/work-placements/nodes/{$structureB[2]->id}/quiz",
            ['assessment_id' => $assessment->id]
        )->assertUnprocessable();

        $this->assertDatabaseCount('work_placements', 1);
    }

    // ==================== MST-72 Assignment definition: description, due date, attachments ====================

    public function test_assignment_is_created_with_description_and_due_date(): void
    {
        $instructor = $this->instructor();
        Sanctum::actingAs($instructor, ['*']);

        [, , $session] = $this->structure();
        $dueAt = now()->addWeek()->toDateString();

        $response = $this->postJson(
            "/api/work-placements/nodes/{$session->id}/assignment",
            [
                'name' => 'Restaurant API Project',
                'description' => 'Build a REST API for managing restaurant orders.',
                'due_at' => $dueAt,
            ]
        )->assertCreated();

        $placementId = $response->json('data.assignments.0.id');
        $assignment = WorkPlacement::findOrFail($placementId)->assignment;

        $this->assertSame('Restaurant API Project', $assignment->title);
        $this->assertSame('Build a REST API for managing restaurant orders.', $assignment->description);
        $this->assertNotNull($assignment->due_at);
        $this->assertSame($dueAt, $assignment->due_at->toDateString());
    }

    public function test_assignment_can_still_be_created_without_description_or_due_date(): void
    {
        $instructor = $this->instructor();
        Sanctum::actingAs($instructor, ['*']);

        [, , $session] = $this->structure();

        $response = $this->postJson(
            "/api/work-placements/nodes/{$session->id}/assignment",
            ['name' => 'Bare Assignment']
        )->assertCreated();

        $assignment = WorkPlacement::findOrFail($response->json('data.assignments.0.id'))->assignment;
        $this->assertNull($assignment->description);
        $this->assertNull($assignment->due_at);
    }

    public function test_multiple_attachments_can_be_uploaded_when_creating_an_assignment(): void
    {
        Storage::fake('local');
        $instructor = $this->instructor();
        Sanctum::actingAs($instructor, ['*']);

        [, , $session] = $this->structure();

        $response = $this->post(
            "/api/work-placements/nodes/{$session->id}/assignment",
            [
                'name' => 'Restaurant API Project',
                'attachments' => [
                    UploadedFile::fake()->create('brief.pdf', 100, 'application/pdf'),
                    UploadedFile::fake()->create('starter.zip', 200, 'application/zip'),
                ],
            ]
        )->assertCreated();

        $placementId = $response->json('data.assignments.0.id');
        $assignmentId = WorkPlacement::findOrFail($placementId)->assignment_id;

        $this->assertDatabaseCount('assignment_attachments', 2);
        $this->assertDatabaseHas('assignment_attachments', [
            'assignment_id' => $assignmentId,
            'original_name' => 'brief.pdf',
        ]);
        $this->assertDatabaseHas('assignment_attachments', [
            'assignment_id' => $assignmentId,
            'original_name' => 'starter.zip',
        ]);

        AssignmentAttachment::where('assignment_id', $assignmentId)->get()->each(
            fn (AssignmentAttachment $attachment) => Storage::disk('local')->assertExists($attachment->path)
        );
    }

    public function test_oversized_assignment_attachment_is_rejected(): void
    {
        Storage::fake('local');
        $instructor = $this->instructor();
        Sanctum::actingAs($instructor, ['*']);

        [, , $session] = $this->structure();

        $this->post(
            "/api/work-placements/nodes/{$session->id}/assignment",
            [
                'name' => 'Restaurant API Project',
                'attachments' => [UploadedFile::fake()->create('huge.zip', 60000, 'application/zip')],
            ]
        )->assertUnprocessable();

        $this->assertDatabaseCount('assignment_attachments', 0);
        $this->assertDatabaseCount('assignments', 0);
    }

    // ==================== Security review fix: content-based attachment validation ====================

    public function test_empty_assignment_attachment_is_rejected(): void
    {
        Storage::fake('local');
        $instructor = $this->instructor();
        Sanctum::actingAs($instructor, ['*']);

        [, , $session] = $this->structure();

        $this->post(
            "/api/work-placements/nodes/{$session->id}/assignment",
            [
                'name' => 'Restaurant API Project',
                'attachments' => [UploadedFile::fake()->create('empty.pdf', 0, 'application/pdf')],
            ]
        )->assertUnprocessable();

        $this->assertDatabaseCount('assignment_attachments', 0);
        $this->assertDatabaseCount('assignments', 0);
    }

    public function test_executable_disguised_with_an_allowed_extension_is_rejected(): void
    {
        Storage::fake('local');
        $instructor = $this->instructor();
        Sanctum::actingAs($instructor, ['*']);

        [, , $session] = $this->structure();

        // Extension "zip" is on the allow-list, but the detected content MIME
        // is a known-dangerous executable type — extensions: alone would let
        // this through; the content check must not.
        $this->post(
            "/api/work-placements/nodes/{$session->id}/assignment",
            [
                'name' => 'Restaurant API Project',
                'attachments' => [UploadedFile::fake()->create('starter.zip', 10, 'application/x-msdownload')],
            ]
        )->assertUnprocessable();

        $this->assertDatabaseCount('assignment_attachments', 0);
        $this->assertDatabaseCount('assignments', 0);
    }

    public function test_pdf_named_file_with_mismatched_content_is_rejected(): void
    {
        Storage::fake('local');
        $instructor = $this->instructor();
        Sanctum::actingAs($instructor, ['*']);

        [, , $session] = $this->structure();

        $this->post(
            "/api/work-placements/nodes/{$session->id}/assignment",
            [
                'name' => 'Restaurant API Project',
                'attachments' => [UploadedFile::fake()->create('brief.pdf', 10, 'text/plain')],
            ]
        )->assertUnprocessable();

        $this->assertDatabaseCount('assignment_attachments', 0);
        $this->assertDatabaseCount('assignments', 0);
    }

    // ==================== Security review fix: physical file cleanup on delete ====================

    public function test_deleting_an_assignment_removes_its_attachment_files_from_disk(): void
    {
        Storage::fake('local');
        $instructor = $this->instructor();
        Sanctum::actingAs($instructor, ['*']);

        [, , $session] = $this->structure();

        $placementId = $this->post(
            "/api/work-placements/nodes/{$session->id}/assignment",
            [
                'name' => 'Restaurant API Project',
                'attachments' => [UploadedFile::fake()->create('brief.pdf', 100, 'application/pdf')],
            ]
        )->assertCreated()->json('data.assignments.0.id');

        $attachment = AssignmentAttachment::firstOrFail();
        $path = $attachment->path;
        Storage::disk('local')->assertExists($path);

        $this->deleteJson("/api/work-placements/{$placementId}")->assertOk();

        $this->assertDatabaseCount('assignment_attachments', 0);
        Storage::disk('local')->assertMissing($path);
    }

    public function test_assignment_resource_returns_description_due_date_and_attachment_metadata_to_the_student(): void
    {
        Storage::fake('local');
        $instructor = $this->instructor();
        Sanctum::actingAs($instructor, ['*']);

        [$diploma, , ] = $this->structure();

        $placementId = $this->post(
            "/api/work-placements/nodes/{$diploma->id}/assignment",
            [
                'name' => 'Diploma Capstone',
                'description' => 'Design and ship a capstone project.',
                'due_at' => now()->addWeeks(2)->toDateString(),
                'attachments' => [UploadedFile::fake()->create('capstone-brief.pdf', 100, 'application/pdf')],
            ]
        )->assertCreated()->json('data.assignments.0.id');

        // Academic Administrator publishes it so it is visible to a student.
        $placement = WorkPlacement::findOrFail($placementId);
        $assignment = $placement->assignment;
        $placement->update(['status' => 'published']);
        $assignment->update(['status' => 'published']);

        // Same title-matching mechanism StudentPortalApiTest already relies on
        // to prove diploma-level visibility: a Group whose name matches the
        // diploma node's title feeds accessibleAcademicNodeIds()'s fallback.
        $studentUser = User::factory()->create();
        $studentUser->assignRole(RoleEnum::STUDENT->value);
        $student = $studentUser->ensureStudentProfile();
        $group = Group::query()->create(['name' => $diploma->title, 'status' => 'active']);
        Enrollment::query()->create([
            'student_id' => $student->id,
            'group_id' => $group->id,
            'status' => 'active',
            'enrolled_at' => now(),
        ]);

        Sanctum::actingAs($studentUser, ['*']);

        $response = $this->getJson('/api/student/assignments')->assertOk();
        $data = collect($response->json('data'))->firstWhere('id', $assignment->id);

        $this->assertNotNull($data, 'The published diploma assignment must appear in the student assignment list.');
        $this->assertSame('Design and ship a capstone project.', $data['description']);
        $this->assertNotNull($data['due_at']);
        $this->assertSame('diploma', $data['academic_parent']['level']);
        $this->assertCount(1, $data['attachments']);
        $this->assertSame('capstone-brief.pdf', $data['attachments'][0]['name']);
    }

    private function instructor(): User
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::INSTRUCTOR->value);

        return $user;
    }

    private function sessionQuizAssessment(User $creator, array $overrides = []): Assessment
    {
        return Assessment::create(array_merge([
            'created_by' => $creator->id,
            'title' => 'Existing Session Quiz',
            'type' => 'session_quiz',
            'is_graded' => true,
            'status' => 'draft',
            'form_count' => 1,
        ], $overrides));
    }

    private function structure(): array
    {
        $diploma = AcademicNode::create([
            'level' => 'diploma',
            'title' => 'Data Diploma '.Str::uuid(),
            'status' => 'active',
        ]);

        $course = $diploma->children()->create([
            'level' => 'course',
            'title' => 'SQL Course',
            'status' => 'active',
        ]);

        $session = $course->children()->create([
            'level' => 'session',
            'title' => 'Joins Session',
            'status' => 'active',
        ]);

        return [$diploma, $course, $session];
    }
}