<?php

namespace App\Services;

use App\Actions\Academic\SyncAcademicStructureSessions;
use App\Enums\InstructorSessionStatus;
use App\Enums\StudentSessionStatus;
use App\Models\AcademicNode;
use App\Models\Assessment;
use App\Models\Attempt;
use App\Models\Course;
use App\Models\CourseSession;
use App\Models\Group;
use App\Models\GroupSession;
use App\Models\LearningCheckpoint;
use App\Models\PlaylistItem;
use App\Models\Student;
use App\Models\StudentProgress;
use App\Models\StudentSessionProgress;
use App\Models\Topic;
use Illuminate\Support\Collection;

class LearningPathService
{
    public function isStudentInGroup(Student $student, Group $group): bool
    {
        return $student->enrollments()
            ->where('group_id', $group->id)
            ->where(function ($q) {
                $q->where('status', 'active')
                  ->orWhereNull('status');
            })
            ->exists();
    }

    public function getGroupCourse(Group $group): ?Course
    {
        if ($group->academic_node_id) {
            $course = Course::query()->where('academic_node_id', $group->academic_node_id)->first();
            if ($course) {
                return $course;
            }

            $node = AcademicNode::query()->find($group->academic_node_id);
            if ($node) {
                $nodeIds = $this->getNodeFamilyIds($node);
                return Course::query()->whereIn('academic_node_id', $nodeIds)->first();
            }
        }

        return Course::query()->first();
    }

    public function getCourseSessions(Group $group, bool $withTopics = false): Collection
    {
        $course = null;

        if ($group->academic_node_id) {
            $node = AcademicNode::query()->find($group->academic_node_id);
            if ($node) {
                $nodeIds = $this->getNodeFamilyIds($node);
                $course = Course::query()->whereIn('academic_node_id', $nodeIds)->first();
                $hasSessions = $course && CourseSession::query()->where('course_id', $course->id)->where('is_active', true)->exists();
                $needsAcademicLink = $course && CourseSession::query()
                    ->where('course_id', $course->id)
                    ->where('is_active', true)
                    ->whereNull('academic_node_id')
                    ->exists();
                if (! $hasSessions || $needsAcademicLink) {
                    $course = app(SyncAcademicStructureSessions::class)->handle($node);
                }
            }
        }

        if (! $course) {
            $course = $this->getGroupCourse($group);
        }

        if (! $course) {
            // A group whose course cannot be resolved has no sessions — it must
            // not be handed every session in the system. Returning them all made
            // separate diplomas show each other's content: an AI group and a
            // Full Stack group saw the same lectures, and a session opened under
            // one diploma played the other's video.
            return CourseSession::query()->whereRaw('1 = 0')->get();
        }

        $query = CourseSession::query()
            ->where('course_id', $course->id)
            ->where('is_active', true)
            ->orderBy('sequence');

        if ($withTopics) {
            $query->with('topics');
        }

        return $query->get();
    }

    public function canAccessSession(Student $student, Group $group, CourseSession $session, ?array $context = null): bool
    {
        if ($context !== null) {
            if (! ($context['is_enrolled'] ?? true)) {
                return false;
            }

            $groupSession = $context['group_sessions']->get($session->id);
            if (! $groupSession || $groupSession->instructor_status !== InstructorSessionStatus::ENDED) {
                return false;
            }

            $checkpoints = $context['unlock_checkpoints_map']->get($session->id, collect());
            foreach ($checkpoints as $checkpoint) {
                if ($checkpoint->is_required) {
                    if (! $this->hasPassedCheckpoint($student, $checkpoint, $context['attempts_by_assessment'] ?? null)) {
                        return false;
                    }
                }
            }

            return true;
        }

        if (! $this->isStudentInGroup($student, $group)) {
            return false;
        }

        $groupSession = GroupSession::query()
            ->where('group_id', $group->id)
            ->where('course_session_id', $session->id)
            ->first();

        if (! $groupSession || $groupSession->instructor_status !== InstructorSessionStatus::ENDED) {
            return false;
        }

        $checkpoints = LearningCheckpoint::query()
            ->where('unlocks_session_id', $session->id)
            ->get();

        foreach ($checkpoints as $checkpoint) {
            if ($checkpoint->is_required) {
                if (! $this->hasPassedCheckpoint($student, $checkpoint)) {
                    return false;
                }
            }
        }

        return true;
    }

    public function hasPassedCheckpoint(Student $student, LearningCheckpoint $checkpoint, mixed $attemptsByAssessment = null): bool
    {
        if ($attemptsByAssessment !== null) {
            $attempts = $attemptsByAssessment instanceof Collection
                ? ($attemptsByAssessment->get($checkpoint->assessment_id) ?? collect())
                : (is_array($attemptsByAssessment) ? ($attemptsByAssessment[$checkpoint->assessment_id] ?? collect()) : collect());

            if ($attempts->isEmpty()) {
                return false;
            }

            foreach ($attempts as $attempt) {
                $score = (float) ($attempt->score ?? 0);
                if ($score >= (float) $checkpoint->pass_percentage) {
                    return true;
                }
            }

            return false;
        }

        $attempts = Attempt::query()
            ->where('student_id', $student->id)
            ->where('assessment_id', $checkpoint->assessment_id)
            ->whereIn('state', ['submitted', 'graded'])
            ->get();

        if ($attempts->isEmpty()) {
            return false;
        }

        foreach ($attempts as $attempt) {
            $score = (float) ($attempt->score ?? 0);
            if ($score >= (float) $checkpoint->pass_percentage) {
                return true;
            }
        }

        return false;
    }

    public function getStudentLearningPath(Student $student, Group $group): array
    {
        $sessions = $this->getCourseSessions($group);
        $sessionIds = $sessions->pluck('id');

        $isEnrolled = $this->isStudentInGroup($student, $group);

        $groupSessions = GroupSession::query()
            ->where('group_id', $group->id)
            ->get()
            ->keyBy('course_session_id');

        $progresses = StudentSessionProgress::query()
            ->where('student_id', $student->id)
            ->where('group_id', $group->id)
            ->get()
            ->keyBy('course_session_id');

        $playlistItems = PlaylistItem::query()
            ->whereIn('course_session_id', $sessionIds)
            ->get()
            ->keyBy('course_session_id');

        $academicNodeIds = $sessions->pluck('academic_node_id')->filter()->unique();
        $academicNodes = $academicNodeIds->isEmpty()
            ? collect()
            : AcademicNode::query()->whereIn('id', $academicNodeIds)->with('parent')->get()->keyBy('id');
        $topicsBySession = $academicNodeIds->isEmpty()
            ? collect()
            : Topic::query()
                ->leafTopics()
                ->active()
                ->whereIn('session_node_id', $academicNodeIds)
                ->ordered()
                ->get()
                ->groupBy('session_node_id');

        $checkpointsMap = LearningCheckpoint::query()
            ->whereIn('trigger_session_id', $sessionIds)
            ->get()
            ->groupBy('trigger_session_id');

        $unlockCheckpointsMap = LearningCheckpoint::query()
            ->whereIn('unlocks_session_id', $sessionIds)
            ->get()
            ->groupBy('unlocks_session_id');

        $allAssessmentIds = $checkpointsMap->flatten()
            ->concat($unlockCheckpointsMap->flatten())
            ->pluck('assessment_id')
            ->unique()
            ->filter()
            ->values()
            ->all();

        $attemptsByAssessment = empty($allAssessmentIds)
            ? collect()
            : Attempt::query()
                ->where('student_id', $student->id)
                ->whereIn('assessment_id', $allAssessmentIds)
                ->whereIn('state', ['submitted', 'graded'])
                ->get()
                ->groupBy('assessment_id');

        $preloadedContext = [
            'is_enrolled' => $isEnrolled,
            'group_sessions' => $groupSessions,
            'unlock_checkpoints_map' => $unlockCheckpointsMap,
            'attempts_by_assessment' => $attemptsByAssessment,
        ];

        $items = [];
        $completedCount = 0;
        $releasedCount = 0;

        foreach ($sessions as $index => $session) {
            $gSession = $groupSessions->get($session->id);
            $isReleased = $gSession && $gSession->instructor_status === InstructorSessionStatus::ENDED;
            if ($isReleased) {
                $releasedCount++;
            }

            $accessible = $this->canAccessSession($student, $group, $session, $preloadedContext);
            $sProgress = $progresses->get($session->id);

            $progressStatus = $sProgress ? $sProgress->status->value : ($accessible ? 'available' : 'locked');
            if ($sProgress && $sProgress->status === StudentSessionStatus::COMPLETED) {
                $completedCount++;
            }

            $videoData = null;
            if ($accessible) {
                $pItem = $playlistItems->get($session->id);
                if ($pItem) {
                    $videoData = [
                        'id' => $pItem->id,
                        'provider' => $pItem->provider,
                        'video_id' => $pItem->video_id,
                        'url' => $pItem->url,
                        'title' => $pItem->title,
                        'duration_seconds' => $pItem->duration_seconds,
                    ];
                }
            }

            $checkpointData = null;
            $cps = $checkpointsMap->get($session->id);
            if ($cps && $cps->isNotEmpty()) {
                $cp = $cps->first();
                $passed = $this->hasPassedCheckpoint($student, $cp, $attemptsByAssessment);
                $checkpointData = [
                    'id' => $cp->id,
                    'assessment_id' => $cp->assessment_id,
                    'title' => $cp->title,
                    'is_required' => $cp->is_required,
                    'pass_percentage' => (float) $cp->pass_percentage,
                    'status' => $passed ? 'passed' : ($accessible ? 'available' : 'locked'),
                ];
            }

            $node = $session->academic_node_id ? $academicNodes->get($session->academic_node_id) : null;
            $courseNode = $node?->parent?->level === 'course' ? $node->parent : null;
            $sessionTopics = $session->academic_node_id
                ? ($topicsBySession->get($session->academic_node_id) ?? collect())
                : collect();

            $items[] = [
                'id' => $session->id,
                'sequence' => $session->sequence,
                'title' => $node?->title,
                'course_title' => $courseNode?->title,
                'availability' => $accessible ? 'available' : 'locked',
                'instructor_status' => $gSession ? $gSession->instructor_status->value : 'not_started',
                'progress_status' => $progressStatus,
                'last_watched_position' => $sProgress?->last_watched_position ?? 0,
                'video' => $videoData,
                'checkpoint' => $checkpointData,
                'topics' => $sessionTopics->map(fn (Topic $topic) => [
                    'id' => $topic->id,
                    'name' => $topic->name,
                ])->values(),
            ];
        }

        $totalSessions = count($sessions);
        $percentage = $totalSessions > 0 ? round(($completedCount / $totalSessions) * 100, 2) : 0.0;

        $this->updateSummaryProgress($student, $group, $items);

        return [
            'group_id' => $group->id,
            'total_sessions' => $totalSessions,
            'released_sessions' => $releasedCount,
            'completed_sessions' => $completedCount,
            'progress_percentage' => $percentage,
            'sessions' => $items,
        ];
    }

    public function getStudentCurrentPosition(Student $student, Group $group): array
    {
        $path = $this->getStudentLearningPath($student, $group);
        $sessions = $path['sessions'];

        $currentSessionSeq = 1;
        $currentModuleId = 1;
        $currentSessionObj = null;

        foreach ($sessions as $s) {
            if ($s['availability'] === 'available') {
                $currentSessionSeq = $s['sequence'];
                $currentSessionObj = $s;
                if ($s['progress_status'] !== 'completed') {
                    break;
                }
            }
        }

        $moduleNumber = (int) ceil($currentSessionSeq / 5);

        return [
            'group_id' => $group->id,
            'current_module' => $moduleNumber,
            'current_session' => $currentSessionSeq,
            'current_session_id' => $currentSessionObj['id'] ?? null,
            'completed_sessions' => $path['completed_sessions'],
            'total_sessions' => $path['total_sessions'],
            'progress_percentage' => $path['progress_percentage'],
        ];
    }

    public function updateSummaryProgress(Student $student, Group $group, array $sessionItems): void
    {
        $currentSessionSeq = 1;
        foreach ($sessionItems as $s) {
            if ($s['availability'] === 'available') {
                $currentSessionSeq = $s['sequence'];
                if ($s['progress_status'] !== 'completed') {
                    break;
                }
            }
        }
        $moduleNumber = (int) ceil($currentSessionSeq / 5);

        StudentProgress::query()->updateOrCreate(
            ['student_id' => (string) $student->id, 'group_id' => (string) $group->id],
            [
                'diploma_id' => (string) ($group->academic_node_id ?? 'default'),
                'current_module' => $moduleNumber,
                'current_session' => $currentSessionSeq,
                'status' => 'active',
            ]
        );
    }

    private function getNodeFamilyIds(AcademicNode $node): array
    {
        $ids = [$node->id];
        foreach ($node->children as $child) {
            $ids = array_merge($ids, $this->getNodeFamilyIds($child));
        }
        return array_unique($ids);
    }
}
