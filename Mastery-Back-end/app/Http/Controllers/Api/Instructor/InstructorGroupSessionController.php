<?php

namespace App\Http\Controllers\Api\Instructor;

use App\Actions\Instructor\EndGroupSession;
use App\Http\Controllers\Controller;
use App\Http\Resources\GroupSessionResource;
use App\Models\CourseSession;
use App\Models\Group;
use App\Policies\GroupSessionPolicy;
use App\Services\LearningPathService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class InstructorGroupSessionController extends Controller
{
    public function __construct(
        private readonly LearningPathService $learningPathService,
        private readonly GroupSessionPolicy $policy,
    ) {
    }

    public function groups(Request $request): JsonResponse
    {
        $user = $request->user();

        $groupIds = $user->academicScopeAssignments()
            ->whereNotNull('group_id')
            ->pluck('group_id')
            ->merge(
                $user->instructorScopes()
                    ->whereNotNull('crm_group_id')
                    ->pluck('crm_group_id')
            )
            ->unique();

        $groups = Group::query()->whereIn('id', $groupIds)->get();

        return $this->success(\App\Http\Resources\GroupResource::collection($groups), 'Instructor groups retrieved successfully');
    }

    public function index(Request $request, Group $group): JsonResponse
    {
        if (! $this->policy->endSession($request->user(), $group, new CourseSession())) {
            return $this->error('Forbidden. You do not manage this group.', 403);
        }

        $sessions = $this->learningPathService->getCourseSessions($group);
        $groupSessions = $group->groupSessions->keyBy('course_session_id');

        $data = $sessions->map(function (CourseSession $session) use ($groupSessions) {
            $gSession = $groupSessions->get($session->id);
            return [
                'id' => $session->id,
                'sequence' => $session->sequence,
                'instructor_status' => $gSession?->instructor_status?->value ?? 'not_started',
                'ended_at' => $gSession?->ended_at?->toISOString(),
                'ended_by' => $gSession?->ended_by,
            ];
        });

        return $this->success([
            'group_id' => $group->id,
            'sessions' => $data,
        ], 'Group sessions retrieved successfully');
    }

    public function endSession(
        Request $request,
        Group $group,
        CourseSession $session,
        EndGroupSession $action
    ): JsonResponse {
        if (! $this->policy->endSession($request->user(), $group, $session)) {
            return $this->error('Forbidden. You cannot manage session releases for this group.', 403);
        }

        $groupSession = $action->handle($request->user(), $group, $session);

        return $this->success(
            new GroupSessionResource($groupSession),
            'Session released successfully for group'
        );
    }
}
