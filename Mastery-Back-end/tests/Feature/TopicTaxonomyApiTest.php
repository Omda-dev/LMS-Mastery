<?php

namespace Tests\Feature;

use App\Enums\QuestionStatus;
use App\Enums\RoleEnum;
use App\Models\AcademicNode;
use App\Models\Question;
use App\Models\Topic;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TopicTaxonomyApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, RoleSeeder::class, RolePermissionSeeder::class]);
    }

    public function test_academic_administrator_can_create_a_group_and_topic(): void
    {
        Sanctum::actingAs($this->userWithRole(RoleEnum::ACADEMIC_ADMINISTRATOR), ['*']);
        $diploma = $this->diploma();

        $groupId = $this->postJson('/api/topics', [
            'diploma_node_id' => $diploma->id,
            'kind' => Topic::KIND_GROUP,
            'name' => 'SQL Fundamentals',
            'display_order' => 1,
        ])->assertCreated()->assertJsonPath('data.kind', Topic::KIND_GROUP)->json('data.id');

        $this->postJson('/api/topics', [
            'diploma_node_id' => $diploma->id,
            'kind' => Topic::KIND_TOPIC,
            'parent_topic_id' => $groupId,
            'name' => 'LEFT JOIN',
            'display_order' => 1,
        ])->assertCreated()->assertJsonPath('data.parent_topic_id', $groupId);

        $this->assertDatabaseHas('topics', [
            'diploma_node_id' => $diploma->id,
            'parent_topic_id' => $groupId,
            'name' => 'LEFT JOIN',
            'status' => Topic::STATUS_ACTIVE,
        ]);
    }

    public function test_system_administrator_can_view_but_cannot_manage_taxonomy(): void
    {
        Sanctum::actingAs($this->userWithRole(RoleEnum::ADMINISTRATOR), ['*']);
        $diploma = $this->diploma();

        $this->getJson("/api/topics/taxonomy/{$diploma->id}")
            ->assertOk()
            ->assertJsonPath('data.diploma.id', $diploma->id);

        $this->postJson('/api/topics', [
            'diploma_node_id' => $diploma->id,
            'kind' => Topic::KIND_GROUP,
            'name' => 'Forbidden Group',
        ])->assertForbidden();
    }

    public function test_instructor_lists_only_active_leaf_topics(): void
    {
        Sanctum::actingAs($this->userWithRole(RoleEnum::INSTRUCTOR), ['*']);
        [$diploma, $group] = $this->diplomaAndGroup();
        $active = $this->topic($diploma, $group, 'Active Topic');
        $this->topic($diploma, $group, 'Retired Topic', Topic::STATUS_RETIRED);

        $this->getJson("/api/topics?diploma_node_id={$diploma->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $active->id)
            ->assertJsonPath('data.0.kind', Topic::KIND_TOPIC)
            ->assertJsonPath('data.0.status', Topic::STATUS_ACTIVE);
    }

    public function test_topic_filter_excludes_topics_from_other_diplomas(): void
    {
        Sanctum::actingAs($this->userWithRole(RoleEnum::INSTRUCTOR), ['*']);
        [$diplomaA, $groupA] = $this->diplomaAndGroup();
        [$diplomaB, $groupB] = $this->diplomaAndGroup();
        $topicA = $this->topic($diplomaA, $groupA, 'Topic in Diploma A');
        $this->topic($diplomaB, $groupB, 'Topic in Diploma B');

        $this->getJson("/api/topics?diploma_node_id={$diplomaA->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $topicA->id)
            ->assertJsonPath('data.0.diploma_node_id', $diplomaA->id);
    }

    public function test_referenced_topic_cannot_be_deleted_and_can_be_retired(): void
    {
        $administrator = $this->userWithRole(RoleEnum::ACADEMIC_ADMINISTRATOR);
        Sanctum::actingAs($administrator, ['*']);
        [$diploma, $group] = $this->diplomaAndGroup();
        $topic = $this->topic($diploma, $group, 'Protected Topic');
        $instructor = $this->userWithRole(RoleEnum::INSTRUCTOR);
        $this->question($instructor, $topic);

        $this->deleteJson("/api/topics/{$topic->id}")
            ->assertStatus(409)
            ->assertJsonPath('code', 'topic_in_use')
            ->assertJsonPath('references.questions', 1)
            ->assertJsonPath('can_retire', true);

        $this->postJson("/api/topics/{$topic->id}/retire")
            ->assertOk()
            ->assertJsonPath('data.status', Topic::STATUS_RETIRED);

        $this->assertDatabaseHas('topics', [
            'id' => $topic->id,
            'status' => Topic::STATUS_RETIRED,
            'retired_by' => $administrator->id,
        ]);
    }

    public function test_unreferenced_topic_can_be_deleted(): void
    {
        Sanctum::actingAs($this->userWithRole(RoleEnum::ACADEMIC_ADMINISTRATOR), ['*']);
        [$diploma, $group] = $this->diplomaAndGroup();
        $topic = $this->topic($diploma, $group, 'Temporary Topic');

        $this->deleteJson("/api/topics/{$topic->id}")->assertOk();

        $this->assertDatabaseMissing('topics', ['id' => $topic->id]);
    }

    public function test_academic_administrator_can_reorder_topics_over_patch(): void
    {
        Sanctum::actingAs($this->userWithRole(RoleEnum::ACADEMIC_ADMINISTRATOR), ['*']);
        [$diploma, $group] = $this->diplomaAndGroup();
        $first = $this->topic($diploma, $group, 'First Topic');
        $second = $this->topic($diploma, $group, 'Second Topic');

        $this->patchJson('/api/topics/reorder', [
            'diploma_node_id' => $diploma->id,
            'items' => [
                ['id' => $first->id, 'display_order' => 2],
                ['id' => $second->id, 'display_order' => 1],
            ],
        ])->assertOk();

        $this->assertDatabaseHas('topics', ['id' => $first->id, 'display_order' => 2]);
        $this->assertDatabaseHas('topics', ['id' => $second->id, 'display_order' => 1]);
    }

    private function diploma(): AcademicNode
    {
        return AcademicNode::create([
            'level' => 'diploma',
            'title' => 'Data Analysis Diploma',
            'status' => 'active',
        ]);
    }

    private function diplomaAndGroup(): array
    {
        $diploma = $this->diploma();
        $group = Topic::create([
            'diploma_node_id' => $diploma->id,
            'name' => 'SQL Fundamentals',
            'kind' => Topic::KIND_GROUP,
            'status' => Topic::STATUS_ACTIVE,
        ]);

        return [$diploma, $group];
    }

    private function topic(AcademicNode $diploma, Topic $group, string $name, string $status = Topic::STATUS_ACTIVE): Topic
    {
        return Topic::create([
            'diploma_node_id' => $diploma->id,
            'parent_topic_id' => $group->id,
            'name' => $name,
            'kind' => Topic::KIND_TOPIC,
            'status' => $status,
            'retired_at' => $status === Topic::STATUS_RETIRED ? now() : null,
        ]);
    }

    private function question(User $creator, Topic $topic): Question
    {
        return Question::create([
            'created_by' => $creator->id,
            'topic_id' => $topic->id,
            'type' => 'numeric',
            'difficulty' => 'easy',
            'language' => 'en',
            'source' => 'human',
            'content' => 'What is two plus two?',
            'correct_answer' => ['correct' => 4],
            'default_points' => 1,
            'status' => QuestionStatus::DRAFT,
        ]);
    }

    private function userWithRole(RoleEnum $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role->value);

        return $user;
    }
}
