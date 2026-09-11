<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Models\AcademicNode;
use App\Models\AcademicScopeAssignment;
use App\Models\Assessment;
use App\Models\Topic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Phase SV-1: every non-empty `rows.*.session_ids` entry on a saved Blueprint
 * must actually belong to the academic module its row's Topic resolves to —
 * reusing the project's existing, conservative Topic -> AI module mapping
 * (QuestionBankTargetResolver, the same resolver AI generation uses),
 * never a second, invented mapping. null/[] is unchanged: "every session in
 * the module" / no restriction.
 */
class BlueprintSessionValidationTest extends TestCase
{
    use RefreshDatabase;

    public function test_instructor_can_save_in_scope_topic_with_valid_session_ids(): void
    {
        $diploma = $this->diploma('AI Mastery');
        $this->seedModule('ai', 1, 'Module One');
        $this->seedSession('ai', 1, '1_0');
        $this->seedSession('ai', 1, '1_1');
        $topic = $this->topicForModule($diploma, 'Module One', 1);
        $instructor = $this->instructorAssignedTo($diploma);
        $assessment = $this->gradedAssessment($instructor);

        Sanctum::actingAs($instructor, ['*']);

        $this->putJson(
            "/api/assessments/{$assessment->id}/blueprint",
            $this->blueprintPayload($topic->id, ['1_0', '1_1'])
        )->assertOk();

        $this->assertDatabaseHas('assessment_blueprint_rows', ['topic_id' => $topic->id]);
    }

    public function test_academic_admin_can_save_topic_with_valid_session_ids(): void
    {
        $diploma = $this->diploma('AI Mastery');
        $this->seedModule('ai', 1, 'Module One');
        $this->seedSession('ai', 1, '1_0');
        $topic = $this->topicForModule($diploma, 'Module One', 1);
        $academic = $this->academicAdmin();
        $assessment = $this->gradedAssessment($academic);

        Sanctum::actingAs($academic, ['*']);

        $this->putJson(
            "/api/assessments/{$assessment->id}/blueprint",
            $this->blueprintPayload($topic->id, ['1_0'])
        )->assertOk();

        $this->assertDatabaseHas('assessment_blueprint_rows', ['topic_id' => $topic->id]);
    }

    public function test_empty_session_ids_array_remains_valid(): void
    {
        $diploma = $this->diploma('AI Mastery');
        $topic = $this->topic($diploma, 'No AI Module Topic');
        $instructor = $this->instructorAssignedTo($diploma);
        $assessment = $this->gradedAssessment($instructor);

        Sanctum::actingAs($instructor, ['*']);

        // No module/sessions seeded at all for this topic — an empty array
        // must still be accepted, since it means "no restriction" and never
        // needs module resolution.
        $this->putJson(
            "/api/assessments/{$assessment->id}/blueprint",
            $this->blueprintPayload($topic->id, [])
        )->assertOk();

        $this->assertDatabaseHas('assessment_blueprint_rows', ['topic_id' => $topic->id]);
    }

    public function test_null_session_ids_remains_valid(): void
    {
        $diploma = $this->diploma('AI Mastery');
        $topic = $this->topic($diploma, 'No AI Module Topic Two');
        $instructor = $this->instructorAssignedTo($diploma);
        $assessment = $this->gradedAssessment($instructor);

        $payload = $this->blueprintPayload($topic->id, []);
        $payload['rows'][0]['session_ids'] = null;

        Sanctum::actingAs($instructor, ['*']);

        $this->putJson("/api/assessments/{$assessment->id}/blueprint", $payload)
            ->assertOk();

        $this->assertDatabaseHas('assessment_blueprint_rows', ['topic_id' => $topic->id]);
    }

    public function test_one_invalid_session_among_valid_returns_422_with_indexed_error(): void
    {
        $diploma = $this->diploma('AI Mastery');
        $this->seedModule('ai', 1, 'Module One');
        $this->seedSession('ai', 1, '1_0');
        $this->seedSession('ai', 1, '1_1');
        $topic = $this->topicForModule($diploma, 'Module One', 1);
        $instructor = $this->instructorAssignedTo($diploma);
        $assessment = $this->gradedAssessment($instructor);

        Sanctum::actingAs($instructor, ['*']);

        $this->putJson(
            "/api/assessments/{$assessment->id}/blueprint",
            $this->blueprintPayload($topic->id, ['1_0', '99_fake'])
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['rows.0.session_ids.1']);

        $this->assertDatabaseMissing('assessment_blueprint_rows', ['topic_id' => $topic->id]);
    }

    public function test_arbitrary_fake_session_string_is_rejected(): void
    {
        $diploma = $this->diploma('AI Mastery');
        $this->seedModule('ai', 1, 'Module One');
        $this->seedSession('ai', 1, '1_0');
        $topic = $this->topicForModule($diploma, 'Module One', 1);
        $instructor = $this->instructorAssignedTo($diploma);
        $assessment = $this->gradedAssessment($instructor);

        Sanctum::actingAs($instructor, ['*']);

        $this->putJson(
            "/api/assessments/{$assessment->id}/blueprint",
            $this->blueprintPayload($topic->id, ['does-not-exist'])
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['rows.0.session_ids.0']);
    }

    public function test_session_belonging_to_another_module_is_rejected(): void
    {
        $diploma = $this->diploma('AI Mastery');
        $this->seedModule('ai', 1, 'Module One');
        $this->seedSession('ai', 1, '1_0');
        $this->seedModule('ai', 2, 'Module Two');
        $this->seedSession('ai', 2, '2_0');
        // Topic resolves to module 1; '2_0' belongs to module 2.
        $topic = $this->topicForModule($diploma, 'Module One', 1);
        $instructor = $this->instructorAssignedTo($diploma);
        $assessment = $this->gradedAssessment($instructor);

        Sanctum::actingAs($instructor, ['*']);

        $this->putJson(
            "/api/assessments/{$assessment->id}/blueprint",
            $this->blueprintPayload($topic->id, ['2_0'])
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['rows.0.session_ids.0']);

        $this->assertDatabaseMissing('assessment_blueprint_rows', ['topic_id' => $topic->id]);
    }

    public function test_no_blueprint_data_is_persisted_after_session_validation_failure(): void
    {
        $diploma = $this->diploma('AI Mastery');
        $this->seedModule('ai', 1, 'Module One');
        $this->seedSession('ai', 1, '1_0');
        $topic = $this->topicForModule($diploma, 'Module One', 1);
        $instructor = $this->instructorAssignedTo($diploma);
        $assessment = $this->gradedAssessment($instructor);

        Sanctum::actingAs($instructor, ['*']);

        $this->putJson(
            "/api/assessments/{$assessment->id}/blueprint",
            $this->blueprintPayload($topic->id, ['not-a-real-session'])
        )->assertUnprocessable();

        $this->assertDatabaseCount('assessment_blueprint_rows', 0);
        $this->assertDatabaseCount('assessment_blueprint_type_counts', 0);
        $this->assertNull($assessment->blueprint()->first());
    }

    public function test_academic_admin_is_unrestricted_by_diploma_scope_but_still_restricted_by_session_module_membership(): void
    {
        $ownDiploma = $this->diploma('AI Mastery');
        $otherDiploma = $this->diploma('Data Engineering');
        $this->seedModule('data_engineering', 1, 'Pipelines');
        $this->seedSession('data_engineering', 1, '1_0');
        $topic = $this->topicForModule($otherDiploma, 'Pipelines', 1);

        $academic = $this->academicAdmin();
        // Even scoped elsewhere, an Academic Administrator may use any diploma's topic.
        AcademicScopeAssignment::query()->create([
            'user_id' => $academic->id,
            'diploma_node_id' => $ownDiploma->id,
        ]);
        $assessment = $this->gradedAssessment($academic);

        Sanctum::actingAs($academic, ['*']);

        // Diploma scope is not the problem — a session from a different module is.
        $this->putJson(
            "/api/assessments/{$assessment->id}/blueprint",
            $this->blueprintPayload($topic->id, ['9_9'])
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['rows.0.session_ids.0']);
        $this->assertDatabaseMissing('assessment_blueprint_rows', ['topic_id' => $topic->id]);

        // The same topic with its own real session succeeds.
        $this->putJson(
            "/api/assessments/{$assessment->id}/blueprint",
            $this->blueprintPayload($topic->id, ['1_0'])
        )->assertOk();
        $this->assertDatabaseHas('assessment_blueprint_rows', ['topic_id' => $topic->id]);
    }

    public function test_duplicate_session_ids_in_the_same_row_are_rejected(): void
    {
        $diploma = $this->diploma('AI Mastery');
        $this->seedModule('ai', 1, 'Module One');
        $this->seedSession('ai', 1, '1_0');
        $topic = $this->topicForModule($diploma, 'Module One', 1);
        $instructor = $this->instructorAssignedTo($diploma);
        $assessment = $this->gradedAssessment($instructor);

        Sanctum::actingAs($instructor, ['*']);

        $this->putJson(
            "/api/assessments/{$assessment->id}/blueprint",
            $this->blueprintPayload($topic->id, ['1_0', '1_0'])
        )->assertUnprocessable();

        $this->assertDatabaseMissing('assessment_blueprint_rows', ['topic_id' => $topic->id]);
    }

    private function diploma(string $title): AcademicNode
    {
        return AcademicNode::query()->create([
            'level' => 'diploma',
            'title' => $title,
            'status' => 'active',
        ]);
    }

    private function topic(AcademicNode $diploma, string $name): Topic
    {
        return Topic::create([
            'name' => $name,
            'diploma_node_id' => $diploma->id,
            'kind' => 'topic',
            'status' => 'active',
        ]);
    }

    private function topicForModule(AcademicNode $diploma, string $moduleName, int $moduleId): Topic
    {
        return Topic::create([
            'name' => $moduleName,
            'diploma_node_id' => $diploma->id,
            'kind' => 'topic',
            'status' => 'active',
            'display_order' => $moduleId,
        ]);
    }

    private function seedModule(string $slug, int $moduleId, string $name): void
    {
        DB::table('modules')->insert([
            'diploma_id' => $slug,
            'module_id' => $moduleId,
            'module_name' => $name,
            'updated_at' => now(),
        ]);
    }

    private function seedSession(string $slug, int $moduleId, string $sessionId): void
    {
        DB::table('sessions_chatbot')->insert([
            'diploma_id' => $slug,
            'module_id' => $moduleId,
            'session_id' => $sessionId,
            'session_name' => "Session {$sessionId}",
            'updated_at' => now(),
        ]);
    }

    private function instructorAssignedTo(AcademicNode $diploma): User
    {
        $instructor = User::factory()->create();
        $instructor->assignRole(RoleEnum::INSTRUCTOR->value);
        AcademicScopeAssignment::query()->create([
            'user_id' => $instructor->id,
            'diploma_node_id' => $diploma->id,
        ]);

        return $instructor;
    }

    private function academicAdmin(): User
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value);

        return $user;
    }

    private function gradedAssessment(User $creator): Assessment
    {
        return Assessment::query()->create([
            'title' => 'Session-Scoped Exam',
            'type' => 'course_exam',
            'form_count' => 1,
            'randomize_item_order' => true,
            'randomize_option_order' => true,
            'duration_minutes' => 45,
            'attempt_limit' => 1,
            'result_selection_rule' => 'highest',
            'result_release_mode' => 'manual',
            'created_by' => $creator->id,
            'is_graded' => true,
            'status' => 'draft',
        ]);
    }

    private function blueprintPayload(string $topicId, array $sessionIds): array
    {
        return [
            'total_marks' => 4,
            'rows' => [[
                'topic_id' => $topicId,
                'easy_count' => 2,
                'medium_count' => 2,
                'hard_count' => 0,
                'session_ids' => $sessionIds,
            ]],
            'type_counts' => [
                ['question_type' => 'single_choice', 'item_count' => 4],
            ],
        ];
    }
}
