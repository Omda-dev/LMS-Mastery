<?php

namespace App\Http\Controllers\Api\Instructor;

use App\Actions\Instructor\EndGroupSession;
use App\Http\Controllers\Controller;
use App\Http\Resources\GroupSessionResource;
use App\Models\AcademicNode;
use App\Models\AcademicScopeAssignment;
use App\Models\CourseSession;
use App\Models\Group;
use App\Models\LearningMaterial;
use App\Models\PlaylistItem;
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

        $sessions = $this->learningPathService->getCourseSessions($group)->load('topics:id,name');
        $groupSessions = $group->groupSessions->keyBy('course_session_id');

        // Everything a session carries, fetched in three queries rather than
        // three per session.
        $videos = PlaylistItem::query()
            ->whereIn('course_session_id', $sessions->pluck('id'))
            ->orderBy('sequence')
            ->get()
            ->keyBy('course_session_id');

        $nodeIds = $sessions->pluck('academic_node_id')->filter()->unique();

        $nodeTitles = $nodeIds->isEmpty()
            ? collect()
            : AcademicNode::query()->whereIn('id', $nodeIds)->pluck('title', 'id');

        // Materials are filed against the academic session node, which is the
        // link course_sessions.academic_node_id exists to preserve. A session
        // synced before that column was added has none, and simply shows no
        // materials rather than borrowing another session's.
        $materials = $nodeIds->isEmpty()
            ? collect()
            : LearningMaterial::query()
                ->whereIn('session_node_id', $nodeIds)
                ->orderBy('name')
                ->get()
                ->groupBy('session_node_id');

        $data = $sessions->map(function (CourseSession $session) use ($groupSessions, $videos, $materials, $nodeTitles) {
            $gSession = $groupSessions->get($session->id);
            $video = $videos->get($session->id);
            $sessionMaterials = $session->academic_node_id
                ? ($materials->get($session->academic_node_id) ?? collect())
                : collect();

            return [
                'id' => $session->id,
                'sequence' => $session->sequence,
                'title' => $session->academic_node_id ? $nodeTitles->get($session->academic_node_id) : null,
                'instructor_status' => $gSession?->instructor_status?->value ?? 'not_started',
                'ended_at' => $gSession?->ended_at?->toISOString(),
                'ended_by' => $gSession?->ended_by,
                'video' => $video ? [
                    'video_id' => $video->video_id,
                    'title' => $video->title,
                    'provider' => $video->provider,
                    'url' => $video->url,
                    'duration_seconds' => $video->duration_seconds,
                ] : null,
                'materials' => $sessionMaterials->map(fn (LearningMaterial $material) => [
                    'id' => $material->id,
                    'name' => $material->name,
                    'mime_type' => $material->mime_type,
                    'size_bytes' => $material->size_bytes,
                    'status' => $material->status,
                ])->values(),
                // What this session teaches. Mastery is measured per topic and
                // the planner picks work by topic, so a session with none is
                // invisible to both however much content it carries.
                'topics' => $session->topics->map(fn ($topic) => [
                    'id' => $topic->id,
                    'name' => $topic->name,
                ])->values(),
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
