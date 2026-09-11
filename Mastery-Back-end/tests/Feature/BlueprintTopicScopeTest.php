<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Models\AcademicNode;
use App\Models\AcademicScopeAssignment;
use App\Models\Assessment;
use App\Models\Topic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Phase AB-1: an Instructor may only build an assessment blueprint from topics
 * whose diploma is inside their AcademicScopeAssignment. Academic Administrators
 * are unrestricted; System Administrators get no academic access at all.
 */
class BlueprintTopicScopeTest extends TestCase
{
    use RefreshDatabase;

    public function test_instructor_can_save_blueprint_with_topic_inside_assigned_diploma(): void
    {
        $diploma = $this->diploma('AI Mastery');
        $topic = $this->topic('Module 1 - Foundations', $diploma);
        $instructor = $this->instructorAssignedTo($diploma);
        $assessment = $this->gradedAssessment($instructor);

        Sanctum::actingAs($instructor, ['*']);

        $this->putJson("/api/assessments/{$assessment->id}/blueprint", $this->blueprintPayload($topic->id))
            ->assertOk();

        $this->assertDatabaseHas('assessment_blueprint_rows', ['topic_id' => $topic->id]);
    }

    public function test_instructor_cannot_save_blueprint_with_topic_outside_assigned_diploma(): void
    {
        $assignedDiploma = $this->diploma('AI Mastery');
        $otherDiploma = $this->diploma('Data Engineering');
        $foreignTopic = $this->topic('Module 1 - Pipelines', $otherDiploma);
        $instructor = $this->instructorAssignedTo($assignedDiploma);
        $assessment = $this->gradedAssessment($instructor);

        Sanctum::actingAs($instructor, ['*']);

        $this->putJson("/api/assessments/{$assessment->id}/blueprint", $this->blueprintPayload($foreignTopic->id))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('rows.0.topic_id');

        $this->assertDatabaseMissing('assessment_blueprint_rows', ['topic_id' => $foreignTopic->id]);
    }

    public function test_instructor_cannot_save_blueprint_with_topic_that_has_no_diploma(): void
    {
        $assignedDiploma = $this->diploma('AI Mastery');
        $orphanTopic = Topic::create(['name' => 'Legacy topic', 'kind' => 'topic', 'status' => 'active']);
        $instructor = $this->instructorAssignedTo($assignedDiploma);
        $assessment = $this->gradedAssessment($instructor);

        Sanctum::actingAs($instructor, ['*']);

        $this->putJson("/api/assessments/{$assessment->id}/blueprint", $this->blueprintPayload($orphanTopic->id))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('rows.0.topic_id');
    }

    public function test_academic_administrator_can_save_blueprint_with_topic_from_any_diploma(): void
    {
        $diplomaA = $this->diploma('AI Mastery');
        $diplomaB = $this->diploma('Data Engineering');
        $topic = $this->topic('Module 1 - Pipelines', $diplomaB);

        $academic = User::factory()->create();
        $academic->assignRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value);
        // Even with a scope pinned to diploma A, the academic stays unrestricted.
        AcademicScopeAssignment::query()->create([
            'user_id' => $academic->id,
            'diploma_node_id' => $diplomaA->id,
        ]);
        $assessment = $this->gradedAssessment($academic);

        Sanctum::actingAs($academic, ['*']);

        $this->putJson("/api/assessments/{$assessment->id}/blueprint", $this->blueprintPayload($topic->id))
            ->assertOk();

        $this->assertDatabaseHas('assessment_blueprint_rows', ['topic_id' => $topic->id]);
    }

    public function test_system_administrator_is_not_granted_academic_blueprint_access(): void
    {
        $diploma = $this->diploma('AI Mastery');
        $topic = $this->topic('Module 1', $diploma);

        $owner = User::factory()->create();
        $owner->assignRole(RoleEnum::INSTRUCTOR->value);
        $assessment = $this->gradedAssessment($owner);

        $system = User::factory()->create();
        $system->assignRole(RoleEnum::SYSTEM_ADMINISTRATOR->value);
        Sanctum::actingAs($system, ['*']);

        $this->putJson("/api/assessments/{$assessment->id}/blueprint", $this->blueprintPayload($topic->id))
            ->assertForbidden();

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

    private function topic(string $name, AcademicNode $diploma): Topic
    {
        return Topic::create([
            'name' => $name,
            'diploma_node_id' => $diploma->id,
            'kind' => 'topic',
            'status' => 'active',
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

    private function gradedAssessment(User $creator): Assessment
    {
        return Assessment::query()->create([
            'title' => 'Scoped Course Exam',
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

    private function blueprintPayload(string $topicId): array
    {
        return [
            'total_marks' => 4,
            'rows' => [[
                'topic_id' => $topicId,
                'easy_count' => 2,
                'medium_count' => 2,
                'hard_count' => 0,
                'session_ids' => [],
            ]],
            'type_counts' => [
                ['question_type' => 'single_choice', 'item_count' => 4],
            ],
        ];
    }
}
