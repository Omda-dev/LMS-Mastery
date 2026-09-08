<?php

namespace Tests\Feature;

use App\Enums\GroupStatus;
use App\Enums\GroupType;
use App\Enums\RoleEnum;
use App\Models\MasteryGroup;
use App\Models\MasteryScore;
use App\Models\Student;
use App\Models\Topic;
use App\Models\User;
use App\Support\AiServiceAccount;
use Database\Seeders\AiServiceUserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AiSmartGroupTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    private const ABILITY = AiServiceAccount::ABILITY_PROPOSE_SMART_GROUP;

    private function aiUser(): User
    {
        $this->seed(AiServiceUserSeeder::class);

        return AiServiceAccount::userOrFail();
    }

    private function validPayload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'AI: Weak in Fractions',
            'purpose' => 'Students repeatedly missing fraction items.',
            'operator' => 'AND',
            'conditions' => [
                ['field' => 'attempt_count', 'operator' => '>=', 'value' => 1],
            ],
        ], $overrides);
    }

    public function test_guest_without_token_is_unauthorized(): void
    {
        $this->postJson('/api/ai/smart-groups', $this->validPayload())->assertUnauthorized();
    }

    public function test_token_without_ability_is_forbidden(): void
    {
        Sanctum::actingAs($this->aiUser(), []);

        $this->postJson('/api/ai/smart-groups', $this->validPayload())->assertForbidden();
    }

    public function test_ai_service_creates_pending_proposal_tagged_as_ai(): void
    {
        $ai = $this->aiUser();
        Sanctum::actingAs($ai, [self::ABILITY]);

        $response = $this->postJson('/api/ai/smart-groups', $this->validPayload());

        $response->assertCreated()
            ->assertJsonPath('data.source', 'ai')
            ->assertJsonPath('data.status', GroupStatus::PENDING_APPROVAL->value);

        $this->assertDatabaseHas('mastery_groups', [
            'id' => $response->json('data.id'),
            'type' => GroupType::SMART->value,
            'status' => GroupStatus::PENDING_APPROVAL->value,
            'source' => 'ai',
            'created_by' => $ai->id,
        ]);
    }

    public function test_invalid_rule_definition_is_rejected(): void
    {
        Sanctum::actingAs($this->aiUser(), [self::ABILITY]);

        $this->postJson('/api/ai/smart-groups', $this->validPayload([
            'conditions' => [
                ['field' => 'topic_mastery', 'operator' => '>=', 'value' => 80],
            ],
        ]))->assertStatus(422);
    }

    public function test_duplicate_proposal_is_rejected_with_conflict(): void
    {
        Sanctum::actingAs($this->aiUser(), [self::ABILITY]);

        $first = $this->postJson('/api/ai/smart-groups', $this->validPayload())->assertCreated();

        $this->postJson('/api/ai/smart-groups', $this->validPayload([
            'name' => 'Different name, same logic',
            'conditions' => [
                ['field' => 'attempt_count', 'value' => 1, 'operator' => '>='],
            ],
        ]))
            ->assertStatus(409)
            ->assertJsonPath('errors.group_id', $first->json('data.id'));
    }

    public function test_ai_proposal_flows_through_academic_approval_to_membership(): void
    {
        $topic = Topic::query()->create([
            'crm_external_id' => 'TOP-AI-SG',
            'name' => 'AI Smart Group Topic',
            'is_active' => true,
        ]);

        $studentUser = User::factory()->create();
        $studentUser->assignRole(RoleEnum::STUDENT->value);
        $student = Student::query()->create([
            'user_id' => $studentUser->id,
            'external_id' => 'STD-'.$studentUser->id,
            'full_name' => 'Flow Student',
            'status' => 'active',
        ]);
        MasteryScore::query()->create([
            'student_id' => $student->id,
            'topic_id' => $topic->id,
            'score' => 88,
            'band' => 'strong',
            'confidence' => 0.9,
            'evidence_count' => 4,
            'calculated_at' => now(),
        ]);

        Sanctum::actingAs($this->aiUser(), [self::ABILITY]);
        $created = $this->postJson('/api/ai/smart-groups', [
            'name' => 'AI: strong in topic',
            'purpose' => 'AI recommendation',
            'operator' => 'AND',
            'focus_topic_id' => $topic->id,
            'conditions' => [
                ['field' => 'topic_mastery', 'topic_id' => $topic->id, 'operator' => '>=', 'value' => 80],
            ],
        ])->assertCreated();

        $groupId = $created->json('data.id');
        $this->assertDatabaseHas('mastery_groups', ['id' => $groupId, 'focus_topic_id' => $topic->id]);

        $academic = User::factory()->create();
        $academic->assignRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value);
        Sanctum::actingAs($academic, ['*']);

        $this->postJson("/api/academic/smart-groups/{$groupId}/review", ['decision' => 'approve'])
            ->assertOk();

        $group = MasteryGroup::query()->findOrFail($groupId);
        $this->assertSame(GroupStatus::ACTIVE->value, $group->status->value);
        $this->assertSame(
            [$student->id],
            $group->smartGroupMemberships()->pluck('student_id')->all(),
        );
    }
}
