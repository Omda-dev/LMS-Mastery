<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Models\AcademicNode;
use App\Models\AcademicScopeAssignment;
use App\Models\Assessment;
use App\Models\Group;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AssessmentAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_instructor_can_create_but_cannot_publish_or_assemble(): void
    {
        $instructor = User::factory()->create();
        $instructor->assignRole(RoleEnum::INSTRUCTOR->value);
        Sanctum::actingAs($instructor, ['*']);

        $assessmentId = $this->postJson('/api/assessments', $this->assessmentPayload())
            ->assertCreated()
            ->json('data.id');

        $this->postJson("/api/assessments/{$assessmentId}/publish")->assertForbidden();
        $this->postJson("/api/assessments/{$assessmentId}/assemble", [
            'delivery_scope' => 'local-test',
            'seed' => 42,
        ])->assertForbidden();
    }

    public function test_academic_administrator_can_publish_an_assessment(): void
    {
        $creator = User::factory()->create();
        $creator->assignRole(RoleEnum::INSTRUCTOR->value);

        $assessment = Assessment::query()->create([
            'created_by' => $creator->id,
            ...$this->assessmentPayload(),
            'is_graded' => false,
            'status' => 'in_review',
        ]);

        $academic = User::factory()->create();
        $academic->assignRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value);
        Sanctum::actingAs($academic, ['*']);

        $this->postJson("/api/assessments/{$assessment->id}/review", [
            'decision' => 'approve',
        ])
            ->assertOk()
            ->assertJsonPath('data.status', 'approved');

        $this->postJson("/api/assessments/{$assessment->id}/publish")
            ->assertOk()
            ->assertJsonPath('data.status', 'published');
    }

    public function test_system_administrator_cannot_manage_academic_assessments(): void
    {
        $system = User::factory()->create();
        $system->assignRole(RoleEnum::SYSTEM_ADMINISTRATOR->value);
        Sanctum::actingAs($system, ['*']);

        $this->getJson('/api/assessments')->assertForbidden();
        $this->postJson('/api/assessments', $this->assessmentPayload())->assertForbidden();
    }

    public function test_instructor_can_assign_only_their_assigned_groups(): void
    {
        $diploma = AcademicNode::query()->create([
            'level' => 'diploma',
            'title' => 'AI Mastery',
            'status' => 'active',
        ]);
        $assignedGroup = Group::query()->create([
            'name' => 'group_001',
            'academic_node_id' => $diploma->id,
            'status' => 'active',
        ]);
        $unassignedGroup = Group::query()->create([
            'name' => 'group_002',
            'academic_node_id' => $diploma->id,
            'status' => 'active',
        ]);

        $instructor = User::factory()->create();
        $instructor->assignRole(RoleEnum::INSTRUCTOR->value);
        AcademicScopeAssignment::query()->create([
            'user_id' => $instructor->id,
            'diploma_node_id' => $diploma->id,
            'group_id' => $assignedGroup->id,
        ]);

        Sanctum::actingAs($instructor, ['*']);

        // Attempting to assign an unassigned group should fail validation
        $this->postJson('/api/assessments', [
            ...$this->assessmentPayload(),
            'group_ids' => [$unassignedGroup->id],
        ])->assertUnprocessable()
          ->assertJsonValidationErrors(['group_ids']);

        // Assigning their own assigned group succeeds
        $response = $this->postJson('/api/assessments', [
            ...$this->assessmentPayload(),
            'group_ids' => [$assignedGroup->id],
        ])->assertCreated();

        $response->assertJsonPath('data.groups.0.id', $assignedGroup->id);
        $response->assertJsonPath('data.groups.0.name', 'group_001');
    }

    private function assessmentPayload(): array
    {
        return [
            'title' => 'SQL Practice Quiz',
            'type' => 'practice_quiz',
            'personalization_enabled' => true,
            'form_count' => 1,
            'randomize_item_order' => true,
            'randomize_option_order' => true,
            'duration_minutes' => 30,
            'attempt_limit' => 3,
            'result_selection_rule' => 'highest',
            'result_release_mode' => 'immediate',
        ];
    }
}
