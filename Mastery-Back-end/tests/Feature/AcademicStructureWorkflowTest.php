<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Models\AcademicNode;
use App\Models\LearningMaterial;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AcademicStructureWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_instructor_requests_diploma_deletion_and_academic_admin_approves_it(): void
    {
        [$diploma, $session] = $this->structure();
        $instructor = $this->userWithRole(RoleEnum::INSTRUCTOR);
        Sanctum::actingAs($instructor, ['*']);

        $this->deleteJson("/api/academic/structure/{$diploma->id}")
            ->assertOk()
            ->assertJsonPath('data.deletion_status', 'requested');

        $this->assertDatabaseHas('academic_nodes', [
            'id' => $diploma->id,
            'deletion_requested_by' => $instructor->id,
        ]);

        $academic = $this->userWithRole(RoleEnum::ACADEMIC_ADMINISTRATOR);
        Sanctum::actingAs($academic, ['*']);
        $this->postJson("/api/academic/structure/{$diploma->id}/deletion-review", ['decision' => 'approve'])
            ->assertOk()
            ->assertJsonPath('data.deleted', true);

        $this->assertDatabaseMissing('academic_nodes', ['id' => $diploma->id]);
        $this->assertDatabaseMissing('academic_nodes', ['id' => $session->id]);
    }

    public function test_system_admin_cannot_review_a_session_deletion_request(): void
    {
        [$diploma, $session] = $this->structure();
        $instructor = $this->userWithRole(RoleEnum::INSTRUCTOR);
        Sanctum::actingAs($instructor, ['*']);
        $this->deleteJson("/api/academic/structure/{$session->id}")->assertOk();

        $system = $this->userWithRole(RoleEnum::SYSTEM_ADMINISTRATOR);
        Sanctum::actingAs($system, ['*']);
        $this->postJson("/api/academic/structure/{$session->id}/deletion-review", ['decision' => 'reject'])
            ->assertForbidden();

        $this->assertDatabaseHas('academic_nodes', [
            'id' => $session->id,
            'deletion_requested_by' => $instructor->id,
        ]);
    }

    public function test_material_uses_stable_academic_node_ids_and_system_cannot_edit_content(): void
    {
        [$diploma, $session] = $this->structure();
        $instructor = $this->userWithRole(RoleEnum::INSTRUCTOR);
        $material = LearningMaterial::query()->create([
            'uploaded_by' => $instructor->id,
            'name' => 'SQL Guide',
            'original_name' => 'sql-guide.pdf',
            'disk' => 'local',
            'path' => 'learning-materials/sql-guide.pdf',
            'size_bytes' => 1024,
            'status' => 'processing',
        ]);

        Sanctum::actingAs($instructor, ['*']);
        $response = $this->patchJson("/api/materials/{$material->id}", [
            'name' => 'SQL Guide Updated',
            'diploma_node_id' => $diploma->id,
            'session_node_id' => $session->id,
        ]);

        // $response->dump();

        $response->assertOk()
            ->assertJsonPath('data.diploma_node_id', $diploma->id)
            ->assertJsonPath('data.session_node_id', $session->id)
            ->assertJsonPath('data.session', 'Session One');

        $system = $this->userWithRole(RoleEnum::SYSTEM_ADMINISTRATOR);
        Sanctum::actingAs($system, ['*']);
        $this->patchJson("/api/materials/{$material->id}", [
            'name' => 'Forbidden edit',
        ])->assertForbidden();
    }

    public function test_material_reviewer_can_record_indexing_outcome_but_instructor_cannot(): void
    {
        $instructor = $this->userWithRole(RoleEnum::INSTRUCTOR);
        $material = LearningMaterial::query()->create([
            'uploaded_by' => $instructor->id,
            'name' => 'Python Guide',
            'original_name' => 'python.pdf',
            'disk' => 'local',
            'path' => 'learning-materials/python.pdf',
            'size_bytes' => 1024,
            'status' => 'processing',
        ]);

        Sanctum::actingAs($instructor, ['*']);
        $this->patchJson("/api/materials/{$material->id}/processing-status", ['status' => 'indexed'])
            ->assertForbidden();

        $academic = $this->userWithRole(RoleEnum::ACADEMIC_ADMINISTRATOR);
        Sanctum::actingAs($academic, ['*']);
        $this->patchJson("/api/materials/{$material->id}/processing-status", ['status' => 'failed', 'error' => 'Vector provider unavailable.'])
            ->assertOk()
            ->assertJsonPath('data.status', 'Failed')
            ->assertJsonPath('data.processing_error', 'Vector provider unavailable.');
    }

    private function structure(): array
    {
        $diploma = AcademicNode::query()->create([
            'level' => 'diploma',
            'title' => 'Data Diploma',
            'status' => 'active',
        ]);
        $session = $diploma->children()->create([
            'level' => 'session',
            'title' => 'Session One',
            'status' => 'active',
        ]);

        return [$diploma, $session];
    }

    private function userWithRole(RoleEnum $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role->value);

        return $user;
    }
}
