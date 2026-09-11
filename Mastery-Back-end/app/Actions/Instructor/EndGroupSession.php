<?php

namespace App\Actions\Instructor;

use App\Enums\InstructorSessionStatus;
use App\Models\CourseSession;
use App\Models\Group;
use App\Models\GroupSession;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class EndGroupSession
{
    public function handle(User $user, Group $group, CourseSession $session): GroupSession
    {
        return DB::transaction(function () use ($user, $group, $session) {
            $groupSession = GroupSession::query()->firstOrCreate(
                [
                    'group_id' => $group->id,
                    'course_session_id' => $session->id,
                ],
                [
                    'instructor_status' => InstructorSessionStatus::NOT_STARTED,
                ]
            );

            if ($groupSession->instructor_status !== InstructorSessionStatus::ENDED) {
                $groupSession->update([
                    'instructor_status' => InstructorSessionStatus::ENDED,
                    'ended_at' => now(),
                    'ended_by' => $user->id,
                ]);
            }

            return $groupSession->fresh(['group', 'courseSession']);
        });
    }
}
