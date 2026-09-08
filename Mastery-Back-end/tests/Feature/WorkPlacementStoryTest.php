<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Models\AcademicNode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

    private function structure(): array
    {
        $diploma = AcademicNode::create([
            'level' => 'diploma',
            'title' => 'Data Diploma',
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