<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Models\Assessment;
use App\Models\AssessmentBlueprintRow;
use App\Models\Topic;
use App\Models\User;
use App\Services\Assessment\BlueprintInspector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Phase UX-2 removed Topic Weight and Personalize per Student from the
 * active product contract per UX-1's audited findings, without dropping
 * either DB column. Phase UX-3 completed the cleanup: both columns are now
 * physically dropped (see the UX-3B migration) and the UX-2 transitional
 * compatibility shim on AssessmentBlueprintRow is gone. These tests prove
 * the code never required either concept, and that the schema no longer
 * carries them either.
 */
class UxCleanupRemovalTest extends TestCase
{
    use RefreshDatabase;

    private function academicAdmin(): User
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value);

        return $user;
    }

    private function managementPayload(array $overrides = []): array
    {
        return array_merge([
            'title' => 'UX Cleanup Exam',
            'type' => 'course_exam',
            'form_count' => 1,
            'randomize_item_order' => true,
            'randomize_option_order' => true,
            'duration_minutes' => 45,
            'attempt_limit' => 1,
            'result_selection_rule' => 'highest',
            'result_release_mode' => 'manual',
        ], $overrides);
    }

    private function gradedAssessment(User $admin, array $overrides = []): Assessment
    {
        return Assessment::create([
            ...$this->managementPayload(),
            'created_by' => $admin->id,
            'is_graded' => true,
            'status' => 'draft',
            ...$overrides,
        ]);
    }

    public function test_assessment_create_no_longer_returns_personalization_enabled(): void
    {
        $admin = $this->academicAdmin();
        Sanctum::actingAs($admin, ['*']);

        $response = $this->postJson('/api/assessments', $this->managementPayload())->assertCreated();

        $this->assertArrayNotHasKey('personalization_enabled', $response->json('data'));
    }

    public function test_assessment_update_no_longer_requires_personalization_enabled(): void
    {
        $admin = $this->academicAdmin();
        Sanctum::actingAs($admin, ['*']);

        $created = $this->postJson('/api/assessments', $this->managementPayload())->assertCreated();
        $id = $created->json('data.id');

        $this->putJson("/api/assessments/{$id}", $this->managementPayload(['title' => 'Renamed']))
            ->assertOk()
            ->assertJsonPath('data.title', 'Renamed');
    }

    public function test_graded_assessment_with_personalization_enabled_true_is_no_longer_rejected(): void
    {
        // Proves the graded-personalization cross-field restriction is gone,
        // not merely relaxed — a stray legacy client sending the key is
        // simply ignored rather than producing a 422.
        $admin = $this->academicAdmin();
        Sanctum::actingAs($admin, ['*']);

        $this->postJson('/api/assessments', $this->managementPayload(['personalization_enabled' => true]))
            ->assertCreated();
    }

    public function test_blueprint_saves_successfully_without_weight_percentage(): void
    {
        // Phase UX-3: no compatibility shim exists anymore (AssessmentBlueprintRow's
        // UX-2 `booted()`/`creating` placeholder-fill was deleted alongside the
        // column drop) — this proves a normal save still succeeds on its own.
        $admin = $this->academicAdmin();
        $topic = Topic::create(['name' => 'UX Cleanup Topic', 'kind' => 'topic', 'status' => 'active']);
        $assessment = $this->gradedAssessment($admin);
        Sanctum::actingAs($admin, ['*']);

        $this->putJson("/api/assessments/{$assessment->id}/blueprint", [
            'total_marks' => 4,
            'rows' => [[
                'topic_id' => $topic->id,
                'easy_count' => 2,
                'medium_count' => 2,
                'hard_count' => 0,
                'session_ids' => [],
            ]],
            'type_counts' => [['question_type' => 'single_choice', 'item_count' => 4]],
        ])->assertOk();

        $row = AssessmentBlueprintRow::query()->where('topic_id', $topic->id)->firstOrFail();
        $this->assertArrayNotHasKey('weight_percentage', $row->getAttributes());
    }

    public function test_blueprint_completeness_no_longer_depends_on_topic_weight(): void
    {
        $admin = $this->academicAdmin();
        $topic = Topic::create(['name' => 'UX Cleanup Completeness Topic', 'kind' => 'topic', 'status' => 'active']);
        $assessment = $this->gradedAssessment($admin);
        $blueprint = $assessment->blueprint()->create(['total_marks' => 4]);
        // A saved row with no weight_percentage supplied at all.
        $blueprint->rows()->create(['topic_id' => $topic->id, 'easy_count' => 2, 'medium_count' => 2, 'hard_count' => 0]);
        $blueprint->typeCounts()->create(['question_type' => 'single_choice', 'item_count' => 4]);

        $reasons = app(BlueprintInspector::class)->reasons($assessment->fresh());

        $this->assertNotContains('topic_weights', $reasons);
        $this->assertSame([], $reasons, 'a fully-specified blueprint must be complete without any weight consideration');
    }

    public function test_assessment_blueprint_rows_table_no_longer_has_weight_percentage_column(): void
    {
        // Phase UX-3B: the column itself is gone — not merely unused.
        $this->assertFalse(Schema::hasColumn('assessment_blueprint_rows', 'weight_percentage'));
    }

    public function test_assessments_table_no_longer_has_personalization_enabled_column(): void
    {
        // Phase UX-3B: the column itself is gone — not merely unused.
        $this->assertFalse(Schema::hasColumn('assessments', 'personalization_enabled'));
    }

    public function test_backend_still_rejects_genuinely_invalid_assessment_fields(): void
    {
        $admin = $this->academicAdmin();
        Sanctum::actingAs($admin, ['*']);

        $this->postJson('/api/assessments', $this->managementPayload(['title' => '']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('title');
    }

    public function test_backend_still_rejects_genuinely_invalid_blueprint_fields(): void
    {
        $admin = $this->academicAdmin();
        $assessment = $this->gradedAssessment($admin);
        Sanctum::actingAs($admin, ['*']);

        $this->putJson("/api/assessments/{$assessment->id}/blueprint", [
            'total_marks' => 0,
            'rows' => [],
            'type_counts' => [],
        ])->assertUnprocessable()->assertJsonValidationErrors(['total_marks', 'rows', 'type_counts']);
    }
}
