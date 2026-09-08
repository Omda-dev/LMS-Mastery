<?php

namespace App\Actions\Groups;

use App\Enums\GroupStatus;
use App\Enums\GroupType;
use App\Models\MasteryGroup;
use App\Models\Student;
use App\Models\User;
use App\Support\InstructorScopeGuard;
use RuntimeException;

/**
 * Instructor-driven manual membership for a Smart Group. Only permitted while the
 * group is still pending approval; once the Academic Administrator has approved
 * it the roster is locked.
 */
class MutateSmartGroupMembers
{
    public const MIN_MEMBERS = 2;

    public function __construct(
        private readonly InstructorScopeGuard $scopeGuard,
    ) {
    }

    public function add(MasteryGroup $group, Student $student, string $actorId): void
    {
        $this->guard($group, $student, $actorId);

        $group->smartGroupMemberships()->firstOrCreate(
            ['student_id' => $student->id],
            [
                'source' => 'manual',
                'added_by' => $actorId,
                'evaluation_id' => null,
                'matched_at' => now(),
            ],
        );
    }

    public function remove(MasteryGroup $group, Student $student, string $actorId): void
    {
        $this->guard($group, $student, $actorId);

        $isMember = $group->smartGroupMemberships()
            ->where('student_id', $student->id)
            ->where('source', 'manual')
            ->exists();

        if ($isMember && $group->smartGroupMemberships()->count() <= self::MIN_MEMBERS) {
            throw new RuntimeException('A group must keep at least '.self::MIN_MEMBERS.' students.');
        }

        $group->smartGroupMemberships()
            ->where('student_id', $student->id)
            ->where('source', 'manual')
            ->delete();
    }

    private function guard(MasteryGroup $group, Student $student, string $actorId): void
    {
        if (($group->type?->value ?? $group->type) !== GroupType::SMART->value) {
            throw new RuntimeException('Not a Smart Group.');
        }

        if (($group->status?->value ?? $group->status) !== GroupStatus::PENDING_APPROVAL->value) {
            throw new RuntimeException('The roster is locked once the group has been reviewed.');
        }

        $actor = User::query()->find($actorId);

        if (! $actor || ! $this->scopeGuard->canAccessStudent($actor, $student)) {
            throw new RuntimeException('Student is outside your scope.');
        }
    }
}
