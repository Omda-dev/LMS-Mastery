<?php

namespace Tests\Feature;

use App\Actions\Groups\CreateSmartGroup;
use App\Actions\Groups\EvaluateSmartGroup;
use App\Actions\Groups\MutateSmartGroupMembers;
use App\Enums\GroupStatus;
use App\Enums\RoleEnum;
use App\Models\MasteryScore;
use App\Models\Student;
use App\Models\Topic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class SmartGroupMembershipTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    public function test_evaluation_keeps_manual_members_and_refreshes_ai_members(): void
    {
        $topic = Topic::query()->create(['crm_external_id' => 'TOP-MM', 'name' => 'MM Topic', 'is_active' => true]);

        $ruleMatch = $this->student('match');
        MasteryScore::query()->create([
            'student_id' => $ruleMatch->id, 'topic_id' => $topic->id,
            'score' => 90, 'band' => 'strong', 'confidence' => 0.9, 'evidence_count' => 3, 'calculated_at' => now(),
        ]);

        $manualOnly = $this->student('manual');

        $group = app(CreateSmartGroup::class)->handle(
            ['name' => 'Blend', 'source' => 'instructor'],
            ['operator' => 'AND', 'conditions' => [
                ['field' => 'topic_mastery', 'topic_id' => $topic->id, 'operator' => '>=', 'value' => 80],
            ]],
        );

        app(MutateSmartGroupMembers::class)->add($group, $manualOnly, (string) $this->privilegedActor()->id);

        app(EvaluateSmartGroup::class)->handle($group->fresh(), 'manual');

        $members = $group->smartGroupMemberships()->get();
        $this->assertEqualsCanonicalizing(
            [$ruleMatch->id, $manualOnly->id],
            $members->pluck('student_id')->all(),
        );
        $this->assertSame('manual', $members->firstWhere('student_id', $manualOnly->id)->source);
        $this->assertSame('ai', $members->firstWhere('student_id', $ruleMatch->id)->source);
    }

    public function test_manual_add_is_blocked_once_group_is_active(): void
    {
        $actor = $this->privilegedActor();
        $group = app(CreateSmartGroup::class)->handle(['name' => 'Locked', 'source' => 'instructor', 'created_by' => $actor->id]);
        $group->update(['status' => GroupStatus::ACTIVE]);

        $this->expectException(RuntimeException::class);
        app(MutateSmartGroupMembers::class)->add($group->fresh(), $this->student('x'), (string) $actor->id);
    }

    public function test_manual_add_is_blocked_for_student_outside_scope(): void
    {
        $instructor = User::factory()->create();
        $instructor->assignRole(RoleEnum::INSTRUCTOR->value);

        $group = app(CreateSmartGroup::class)->handle(['name' => 'Scoped', 'source' => 'instructor', 'created_by' => $instructor->id]);

        $this->expectException(RuntimeException::class);
        app(MutateSmartGroupMembers::class)->add($group, $this->student('out'), (string) $instructor->id);
    }

    private function privilegedActor(): User
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value);

        return $user;
    }

    private function student(string $tag): Student
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::STUDENT->value);

        return Student::query()->create([
            'user_id' => $user->id,
            'external_id' => "STD-{$tag}-{$user->id}",
            'full_name' => "Student {$tag}",
            'status' => 'active',
        ]);
    }
}
