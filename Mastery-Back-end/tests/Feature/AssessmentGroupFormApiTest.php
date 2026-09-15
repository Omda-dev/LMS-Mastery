<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Models\Assessment;
use App\Models\AssessmentForm;
use App\Models\AssessmentGroupForm;
use App\Models\Group;
use App\Models\Question;
use App\Models\Topic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Group -> Form assignment (assessment_group_forms) — CRUD/validation, and
 * publish blocked while incomplete. Assembly itself (DeterministicAssemblyService)
 * is unchanged and untested here — see AssessmentAssemblyApiTest.
 */
class AssessmentGroupFormApiTest extends TestCase
{
    use RefreshDatabase;

    private function academicAdmin(): User
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value);

        return $user;
    }

    /** A graded, blueprint-complete assessment with $groupCount assigned groups and one form already assembled per group. */
    private function assessmentWithForms(User $admin, int $groupCount): array
    {
        $topic = Topic::create(['name' => 'Group Form Topic ' . uniqid()]);
        for ($i = 0; $i < 5; $i++) {
            Question::create([
                'created_by' => $admin->id, 'topic_id' => $topic->id, 'source' => 'human',
                'status' => 'approved', 'difficulty' => 'medium', 'default_points' => 1,
                'language' => 'en', 'type' => 'single_choice', 'content' => "Q{$i}",
                'options' => ['A', 'B'], 'correct_answer' => ['correct' => 'A'],
            ]);
        }

        $assessment = Assessment::create([
            'title' => 'Group Form Exam', 'type' => 'course_exam', 'form_count' => 1,
            'duration_minutes' => 45, 'result_release_mode' => 'manual',
            'created_by' => $admin->id, 'is_graded' => true, 'status' => 'draft',
        ]);
        $blueprint = $assessment->blueprint()->create(['total_marks' => 2]);
        $blueprint->rows()->create(['topic_id' => $topic->id, 'easy_count' => 0, 'medium_count' => 2, 'hard_count' => 0]);
        $blueprint->typeCounts()->create(['question_type' => 'single_choice', 'item_count' => 2]);

        $groups = collect($groupCount > 0 ? range(1, $groupCount) : [])
            ->map(fn ($i) => Group::create(['name' => "Group {$i}", 'status' => 'active']));
        $assessment->groups()->sync($groups->pluck('id')->all());

        Sanctum::actingAs($admin, ['*']);
        $this->postJson("/api/assessments/{$assessment->id}/assemble", ['audience_key' => 'group-form-test', 'seed' => 909])
            ->assertOk();

        $forms = $assessment->forms()->orderBy('form_index')->get();

        return [$assessment->fresh(), $groups->values(), $forms];
    }

    // Group A maps to Form A / Group B maps to Form B
    public function test_group_a_maps_to_form_a_and_group_b_maps_to_form_b(): void
    {
        $admin = $this->academicAdmin();
        [$assessment, $groups, $forms] = $this->assessmentWithForms($admin, 2);

        $this->putJson("/api/assessments/{$assessment->id}/group-forms", [
            'mappings' => [
                ['group_id' => $groups[0]->id, 'assessment_form_id' => $forms[0]->id],
                ['group_id' => $groups[1]->id, 'assessment_form_id' => $forms[1]->id],
            ],
        ])->assertOk()
            ->assertJsonCount(2, 'data.mappings');

        $this->assertDatabaseHas('assessment_group_forms', ['group_id' => $groups[0]->id, 'assessment_form_id' => $forms[0]->id]);
        $this->assertDatabaseHas('assessment_group_forms', ['group_id' => $groups[1]->id, 'assessment_form_id' => $forms[1]->id]);
    }

    // Same form cannot be mapped to two groups
    public function test_the_same_form_cannot_be_mapped_to_two_groups(): void
    {
        $admin = $this->academicAdmin();
        [$assessment, $groups, $forms] = $this->assessmentWithForms($admin, 2);

        $this->putJson("/api/assessments/{$assessment->id}/group-forms", [
            'mappings' => [
                ['group_id' => $groups[0]->id, 'assessment_form_id' => $forms[0]->id],
                ['group_id' => $groups[1]->id, 'assessment_form_id' => $forms[0]->id],
            ],
        ])->assertStatus(422)->assertJsonValidationErrors(['mappings.1.assessment_form_id']);

        $this->assertDatabaseCount('assessment_group_forms', 0);
    }

    // Group must belong to this assessment
    public function test_group_must_belong_to_this_assessment(): void
    {
        $admin = $this->academicAdmin();
        [$assessment, , $forms] = $this->assessmentWithForms($admin, 1);
        $foreignGroup = Group::create(['name' => 'Foreign Group', 'status' => 'active']);

        $this->putJson("/api/assessments/{$assessment->id}/group-forms", [
            'mappings' => [['group_id' => $foreignGroup->id, 'assessment_form_id' => $forms[0]->id]],
        ])->assertStatus(422)->assertJsonValidationErrors(['mappings.0.group_id']);
    }

    // Form must belong to this assessment
    public function test_form_must_belong_to_this_assessment(): void
    {
        $admin = $this->academicAdmin();
        [$assessment, $groups] = $this->assessmentWithForms($admin, 1);
        [$otherAssessment, , $otherForms] = $this->assessmentWithForms($admin, 1);

        $this->putJson("/api/assessments/{$assessment->id}/group-forms", [
            'mappings' => [['group_id' => $groups[0]->id, 'assessment_form_id' => $otherForms[0]->id]],
        ])->assertStatus(422)->assertJsonValidationErrors(['mappings.0.assessment_form_id']);
    }

    // Publish blocked if assigned group is unmapped
    public function test_publish_is_blocked_when_an_assigned_group_is_unmapped(): void
    {
        $admin = $this->academicAdmin();
        [$assessment, $groups, $forms] = $this->assessmentWithForms($admin, 2);

        // Only group 0 is mapped — group 1 is left unmapped.
        $this->putJson("/api/assessments/{$assessment->id}/group-forms", [
            'mappings' => [['group_id' => $groups[0]->id, 'assessment_form_id' => $forms[0]->id]],
        ])->assertOk();

        $this->postJson("/api/assessments/{$assessment->id}/publish")
            ->assertStatus(422)
            ->assertJsonPath('errors.reason', 'unmapped_groups');
    }

    // Publish blocked if any form/group mapping is incomplete (form count vs. ready forms mismatch)
    public function test_publish_is_blocked_when_ready_forms_fall_short_of_assigned_groups(): void
    {
        $admin = $this->academicAdmin();
        [$assessment, $groups] = $this->assessmentWithForms($admin, 2);
        // Delete one of the two assembled forms so only 1 of 2 required exists.
        $assessment->forms()->latest('form_index')->first()->delete();

        $this->postJson("/api/assessments/{$assessment->id}/publish")
            ->assertStatus(422)
            ->assertJsonPath('errors.forms.required', 2);
    }

    // Publish succeeds once every group has exactly one mapped form and every form is mapped
    public function test_publish_succeeds_once_every_group_and_form_is_mapped(): void
    {
        $admin = $this->academicAdmin();
        [$assessment, $groups, $forms] = $this->assessmentWithForms($admin, 2);

        $this->putJson("/api/assessments/{$assessment->id}/group-forms", [
            'mappings' => [
                ['group_id' => $groups[0]->id, 'assessment_form_id' => $forms[0]->id],
                ['group_id' => $groups[1]->id, 'assessment_form_id' => $forms[1]->id],
            ],
        ])->assertOk();

        $this->postJson("/api/assessments/{$assessment->id}/publish")
            ->assertOk()
            ->assertJsonPath('data.status', 'published');
    }

    // Zero assigned groups: publish is unaffected by the new group-mapping gate.
    public function test_publish_is_unaffected_for_a_zero_group_assessment(): void
    {
        $admin = $this->academicAdmin();
        [$assessment] = $this->assessmentWithForms($admin, 0);

        $this->postJson("/api/assessments/{$assessment->id}/publish")
            ->assertOk()
            ->assertJsonPath('data.status', 'published');
    }

    // Stale mappings disappear after legitimate reassembly
    public function test_stale_mappings_disappear_after_reassembly(): void
    {
        $admin = $this->academicAdmin();
        [$assessment, $groups, $forms] = $this->assessmentWithForms($admin, 2);

        $this->putJson("/api/assessments/{$assessment->id}/group-forms", [
            'mappings' => [
                ['group_id' => $groups[0]->id, 'assessment_form_id' => $forms[0]->id],
                ['group_id' => $groups[1]->id, 'assessment_form_id' => $forms[1]->id],
            ],
        ])->assertOk();
        $this->assertDatabaseCount('assessment_group_forms', 2);

        // A genuine reassembly: a THIRD group is assigned, so the server
        // now derives form_count=3 for the SAME persisted seed
        // (AssemblySeedResolver reuses it — no explicit seed sent here) —
        // the existing 2-form set no longer satisfies the new count, so
        // DeterministicAssemblyService deletes it and creates a fresh
        // 3-form set. The FK cascade must take the stale mappings with it.
        $groups->push(Group::create(['name' => 'Group 3', 'status' => 'active']));
        $assessment->groups()->sync($groups->pluck('id')->all());

        $this->postJson("/api/assessments/{$assessment->id}/assemble", ['audience_key' => 'group-form-test'])
            ->assertOk()
            ->assertJsonCount(3, 'data.forms');

        $this->assertDatabaseCount('assessment_group_forms', 0);

        // Publish must now require re-mapping the new forms.
        $this->postJson("/api/assessments/{$assessment->id}/publish")
            ->assertStatus(422)
            ->assertJsonPath('errors.reason', 'unmapped_groups');
    }

    public function test_unauthorized_user_cannot_update_group_forms(): void
    {
        $admin = $this->academicAdmin();
        [$assessment, $groups, $forms] = $this->assessmentWithForms($admin, 1);

        $instructor = User::factory()->create();
        $instructor->assignRole(RoleEnum::INSTRUCTOR->value);
        Sanctum::actingAs($instructor, ['*']);

        $this->putJson("/api/assessments/{$assessment->id}/group-forms", [
            'mappings' => [['group_id' => $groups[0]->id, 'assessment_form_id' => $forms[0]->id]],
        ])->assertForbidden();
    }
}
