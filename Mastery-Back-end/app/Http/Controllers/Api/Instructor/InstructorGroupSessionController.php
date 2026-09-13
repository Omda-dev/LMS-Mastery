<?php

namespace App\Http\Controllers\Api\Instructor;

use App\Actions\Instructor\EndGroupSession;
use App\Http\Controllers\Controller;
use App\Http\Resources\GroupSessionResource;
use App\Models\AcademicScopeAssignment;
use App\Models\CourseSession;
use App\Models\Group;
use App\Models\Student;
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

    public function students(Request $request, Group $group): JsonResponse
    {
        if (! $this->policy->endSession($request->user(), $group, new CourseSession())) {
            return $this->error('Forbidden. You do not manage this group.', 403);
        }

        $enrolled = $group->students()
            ->wherePivot('status', 'active')
            ->with('user:id,name,email')
            ->get();

        $assignmentUserIds = AcademicScopeAssignment::query()
            ->where('group_id', $group->id)
            ->pluck('user_id');

        $scoped = Student::query()
            ->whereIn('user_id', $assignmentUserIds)
            ->with('user:id,name,email')
            ->get();

        $students = $enrolled
            ->concat($scoped)
            ->unique('id')
            ->sortBy(fn (Student $student) => strtolower($student->full_name ?: $student->user?->name ?: ''))
            ->values()
            ->map(fn (Student $student) => [
                'id' => $student->id,
                'name' => $student->full_name ?: $student->user?->name,
                'email' => $student->user?->email,
            ]);

        return $this->success([
            'group' => [
                'id' => $group->id,
                'name' => $group->name,
            ],
            'count' => $students->count(),
            'items' => $students,
        ], 'Group students retrieved successfully');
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
