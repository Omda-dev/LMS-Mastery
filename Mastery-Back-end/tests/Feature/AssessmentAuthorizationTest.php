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

    public function test_academic_created_assessment_starts_as_draft_and_publishes_directly(): void
    {
        $academic = User::factory()->create();
        $academic->assignRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value);
        Sanctum::actingAs($academic, ['*']);

        $assessmentId = $this->postJson('/api/assessments', $this->assessmentPayload())
            ->assertCreated()
            ->assertJsonPath('data.status', 'draft')
            ->json('data.id');

        // No review round-trip — the academic publishes their own draft.
        $this->postJson("/api/assessments/{$assessmentId}/publish")
            ->assertOk()
            ->assertJsonPath('data.status', 'published');
    }

    public function test_instructor_only_sees_their_own_assessments(): void
    {
        $mine = User::factory()->create();
        $mine->assignRole(RoleEnum::INSTRUCTOR->value);
        $other = User::factory()->create();
        $other->assignRole(RoleEnum::INSTRUCTOR->value);

        Assessment::query()->create([...$this->assessmentPayload(), 'title' => 'Mine', 'created_by' => $mine->id, 'is_graded' => false, 'status' => 'draft']);
        Assessment::query()->create([...$this->assessmentPayload(), 'title' => 'Theirs', 'created_by' => $other->id, 'is_graded' => false, 'status' => 'draft']);

        Sanctum::actingAs($mine, ['*']);
        $titles = collect($this->getJson('/api/assessments')->assertOk()->json('data.items'))->pluck('title');

        $this->assertEqualsCanonicalizing(['Mine'], $titles->all());
    }

    public function test_graded_assessment_cannot_be_submitted_for_review_without_a_blueprint(): void
    {
        $instructor = User::factory()->create();
        $instructor->assignRole(RoleEnum::INSTRUCTOR->value);
        $assessment = Assessment::query()->create([
            ...$this->assessmentPayload(),
            'type' => 'course_exam',
            'created_by' => $instructor->id,
            'is_graded' => true,
            'status' => 'draft',
        ]);

        Sanctum::actingAs($instructor, ['*']);
        $this->postJson("/api/assessments/{$assessment->id}/submit-review")
            ->assertStatus(422);
    }

    public function test_academic_can_edit_an_assessment_while_it_is_in_review(): void
    {
        $instructor = User::factory()->create();
        $instructor->assignRole(RoleEnum::INSTRUCTOR->value);
        $assessment = Assessment::query()->create([
            ...$this->assessmentPayload(),
            'created_by' => $instructor->id,
            'is_graded' => false,
            'status' => 'in_review',
        ]);

        $academic = User::factory()->create();
        $academic->assignRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value);
        Sanctum::actingAs($academic, ['*']);

        $this->putJson("/api/assessments/{$assessment->id}", [
            ...$this->assessmentPayload(),
            'title' => 'Fixed by academic',
        ])->assertOk()->assertJsonPath('data.title', 'Fixed by academic');
    }

    public function test_instructor_cannot_edit_an_assessment_while_it_is_in_review(): void
    {
        $instructor = User::factory()->create();
        $instructor->assignRole(RoleEnum::INSTRUCTOR->value);
        $assessment = Assessment::query()->create([
            ...$this->assessmentPayload(),
            'created_by' => $instructor->id,
            'is_graded' => false,
            'status' => 'in_review',
        ]);

        Sanctum::actingAs($instructor, ['*']);
        $this->putJson("/api/assessments/{$assessment->id}", [
            ...$this->assessmentPayload(),
            'title' => 'Sneaky edit',
        ])->assertStatus(422);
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

    /**
     * Regression for the "Assigned Groups moved to Assessment Builder"
     * change: AssessmentEditor's settings-save payload no longer includes
     * group_ids at all, so an ordinary settings edit must never wipe
     * existing group assignments — only a request that positively includes
     * group_ids may change them (AssessmentManagementController::update()'s
     * `array_key_exists('group_ids', $validated)` check).
     */
    public function test_update_without_group_ids_leaves_existing_group_assignment_untouched(): void
    {
        $diploma = AcademicNode::query()->create(['level' => 'diploma', 'title' => 'Full Stack', 'status' => 'active']);
        $groupA = Group::query()->create(['name' => 'group_a', 'academic_node_id' => $diploma->id, 'status' => 'active']);
        $groupB = Group::query()->create(['name' => 'group_b', 'academic_node_id' => $diploma->id, 'status' => 'active']);

        $academic = User::factory()->create();
        $academic->assignRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value);
        Sanctum::actingAs($academic, ['*']);

        $assessment = Assessment::query()->create([
            ...$this->assessmentPayload(),
            'created_by' => $academic->id,
            'is_graded' => false,
            'status' => 'draft',
        ]);
        $assessment->groups()->sync([$groupA->id, $groupB->id]);

        // A settings-only edit (e.g. changing duration) must never include
        // group_ids — exactly what AssessmentEditor now sends.
        $this->putJson("/api/assessments/{$assessment->id}", [
            ...$this->assessmentPayload(),
            'duration_minutes' => 45,
        ])
            ->assertOk()
            ->assertJsonPath('data.duration_minutes', 45);

        $this->assertEqualsCanonicalizing(
            [$groupA->id, $groupB->id],
            $assessment->fresh()->groups()->pluck('groups.id')->all(),
        );
    }

    /**
     * Regression for the same change: Assessment Builder's new Assigned
     * Groups control persists via a request that DOES include group_ids —
     * that request must still correctly resync the group list, exactly as
     * AssessmentEditor's old combined payload always did.
     */
    public function test_update_with_group_ids_resyncs_group_assignment(): void
    {
        $diploma = AcademicNode::query()->create(['level' => 'diploma', 'title' => 'Full Stack', 'status' => 'active']);
        $groupA = Group::query()->create(['name' => 'group_a', 'academic_node_id' => $diploma->id, 'status' => 'active']);
        $groupB = Group::query()->create(['name' => 'group_b', 'academic_node_id' => $diploma->id, 'status' => 'active']);

        $academic = User::factory()->create();
        $academic->assignRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value);
        Sanctum::actingAs($academic, ['*']);

        $assessment = Assessment::query()->create([
            ...$this->assessmentPayload(),
            'created_by' => $academic->id,
            'is_graded' => false,
            'status' => 'draft',
        ]);
        $assessment->groups()->sync([$groupA->id]);

        $this->putJson("/api/assessments/{$assessment->id}", [
            ...$this->assessmentPayload(),
            'group_ids' => [$groupB->id],
        ])->assertOk();

        $this->assertEqualsCanonicalizing([$groupB->id], $assessment->fresh()->groups()->pluck('groups.id')->all());
    }

    private function assessmentPayload(): array
    {
        return [
            'title' => 'SQL Practice Quiz',
            'type' => 'practice_quiz',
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
