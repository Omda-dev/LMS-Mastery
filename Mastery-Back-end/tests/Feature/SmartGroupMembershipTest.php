<?php

namespace Tests\Feature;

use App\Actions\Groups\CreateSmartGroup;
use App\Actions\Groups\EvaluateSmartGroup;
use App\Actions\Groups\MutateSmartGroupMembers;
use App\Enums\GroupStatus;
use App\Enums\RoleEnum;
use App\Models\AcademicNode;
use App\Models\AcademicScopeAssignment;
use App\Models\Enrollment;
use App\Models\Group;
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

    /**
     * Regression: evaluation ran the rule against every student in the database
     * while preview and creation were limited to the instructor's own students.
     * An instructor could preview two matches, then re-evaluate the approved
     * group and have it fill with students they do not teach.
     */
    public function test_evaluation_is_limited_to_the_students_the_creator_teaches(): void
    {
        $topic = Topic::query()->create(['crm_external_id' => 'TOP-SCOPE', 'name' => 'Scope Topic', 'is_active' => true]);

        $diploma = AcademicNode::query()->create(['level' => 'diploma', 'title' => 'Scoped Diploma', 'status' => 'active']);
        $taughtGroup = Group::query()->create(['name' => 'taught_group', 'academic_node_id' => $diploma->id, 'status' => 'active']);

        $instructor = User::factory()->create();
        $instructor->assignRole(RoleEnum::INSTRUCTOR->value);
        AcademicScopeAssignment::query()->create([
            'user_id' => $instructor->id,
            'diploma_node_id' => $diploma->id,
            'group_id' => $taughtGroup->id,
        ]);

        // Both students match the rule; only one of them is in the instructor's group.
        $mine = $this->student('mine');
        $theirs = $this->student('theirs');
        foreach ([$mine, $theirs] as $student) {
            MasteryScore::query()->create([
                'student_id' => $student->id, 'topic_id' => $topic->id,
                'score' => 30, 'band' => 'weak', 'confidence' => 0.9, 'evidence_count' => 3, 'calculated_at' => now(),
            ]);
        }

        Enrollment::query()->create([
            'student_id' => $mine->id,
            'group_id' => $taughtGroup->id,
            'status' => 'active',
            'enrolled_at' => now(),
        ]);

        $group = app(CreateSmartGroup::class)->handle(
            ['name' => 'Scoped Remediation', 'source' => 'instructor', 'created_by' => $instructor->id],
            ['operator' => 'AND', 'conditions' => [
                ['field' => 'topic_mastery', 'topic_id' => $topic->id, 'operator' => '<', 'value' => 60],
            ]],
        );

        app(EvaluateSmartGroup::class)->handle($group->fresh(), 'manual');

        $this->assertSame(
            [$mine->id],
            $group->fresh()->smartGroupMemberships()->pluck('student_id')->all(),
            'A re-evaluation must not pull in a student the instructor does not teach.',
        );
    }

    /**
     * The counterpart to the test above: a proposal from the AI service, or a
     * group an academic administrator owns, is deliberately system-wide and must
     * keep matching across the whole student body.
     */
    public function test_evaluation_is_not_limited_for_a_privileged_creator(): void
    {
        $topic = Topic::query()->create(['crm_external_id' => 'TOP-WIDE', 'name' => 'Wide Topic', 'is_active' => true]);

        $mine = $this->student('wide-a');
        $theirs = $this->student('wide-b');
        foreach ([$mine, $theirs] as $student) {
            MasteryScore::query()->create([
                'student_id' => $student->id, 'topic_id' => $topic->id,
                'score' => 30, 'band' => 'weak', 'confidence' => 0.9, 'evidence_count' => 3, 'calculated_at' => now(),
            ]);
        }

        $group = app(CreateSmartGroup::class)->handle(
            ['name' => 'Wide Remediation', 'source' => 'ai', 'created_by' => $this->privilegedActor()->id],
            ['operator' => 'AND', 'conditions' => [
                ['field' => 'topic_mastery', 'topic_id' => $topic->id, 'operator' => '<', 'value' => 60],
            ]],
        );

        app(EvaluateSmartGroup::class)->handle($group->fresh(), 'manual');

        $this->assertEqualsCanonicalizing(
            [$mine->id, $theirs->id],
            $group->fresh()->smartGroupMemberships()->pluck('student_id')->all(),
        );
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
