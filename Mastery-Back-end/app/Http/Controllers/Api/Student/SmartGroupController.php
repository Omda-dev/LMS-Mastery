<?php

namespace App\Http\Controllers\Api\Student;

use App\Enums\GroupStatus;
use App\Enums\GroupType;
use App\Http\Controllers\Controller;
use App\Models\SmartGroupMembership;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SmartGroupController extends Controller
{
    use ResolvesStudentProfile;

    public function index(Request $request): JsonResponse
    {
        $student = $this->studentFor($request);

        $completedSessionIds = \App\Models\StudentSessionProgress::query()
            ->where('student_id', $student->id)
            ->where('status', \App\Enums\StudentSessionStatus::COMPLETED->value)
            ->pluck('course_session_id')
            ->map(fn ($id) => (string) $id)
            ->all();

        $memberships = SmartGroupMembership::query()
            ->where('student_id', $student->id)
            ->whereHas('group', fn ($query) => $query->where('type', GroupType::SMART->value)->where('status', GroupStatus::ACTIVE->value))
            ->with(['group.focusTopic', 'group.creator'])
            ->latest('matched_at')
            ->get()
            ->map(function (SmartGroupMembership $membership) use ($completedSessionIds) {
                $group = $membership->group;
                $topic = $group->focusTopic;

                $targetSessionIds = $group->target_session_ids;
                $sessions = collect();

                if (! empty($targetSessionIds)) {
                    $sessions = \App\Models\CourseSession::query()
                        ->whereIn('id', (array) $targetSessionIds)
                        ->orderBy('sequence')
                        ->get();
                } elseif ($topic) {
                    $sessions = $topic->sessionTopics()
                        ->with('session')
                        ->get()
                        ->pluck('session')
                        ->filter()
                        ->sortBy('sequence')
                        ->values();
                }

                $modNum = null;
                if ($topic && preg_match('/\d+/', $topic->name, $matches)) {
                    $modNum = $matches[0];
                }

                $sessionsData = $sessions->map(function ($sess) use ($modNum, $completedSessionIds) {
                    $materials = \App\Models\LearningMaterial::query()
                        ->where(function ($q) use ($sess, $modNum) {
                            $q->where('session_node_id', $sess->id);
                            if ($modNum) {
                                $q->orWhere(function ($sub) use ($sess, $modNum) {
                                    $sub->where('name', 'ILIKE', "%Module{$modNum}%Session{$sess->sequence}%")
                                        ->orWhere('name', 'ILIKE', "%Module_{$modNum}%Session_{$sess->sequence}%")
                                        ->orWhere('name', 'ILIKE', "%Mod{$modNum}%Session{$sess->sequence}%");
                                });
                            }
                        })
                        ->get(['id', 'name', 'mime_type']);

                    $isCompleted = in_array((string) $sess->id, $completedSessionIds, true);

                    $title = $sess->academicNode?->title ?: "Session {$sess->sequence}";

                    return [
                        'id' => $sess->id,
                        'sequence' => $sess->sequence,
                        'name' => $title,
                        'completed' => $isCompleted,
                        'materials' => $materials->map(fn ($m) => [
                            'id' => $m->id,
                            'name' => $m->name,
                            'url' => url("/api/materials/{$m->id}/download"),
                        ]),
                    ];
                });

                return [
                    'id' => $membership->id,
                    'joined_at' => $membership->matched_at?->toISOString(),
                    'source' => $membership->source,
                    'group' => [
                        'id' => $group->id,
                        'name' => $group->name,
                        'purpose' => $group->purpose,
                        'source' => $group->source,
                        'topic' => $topic?->name,
                        'focus_topic_id' => $group->focus_topic_id,
                        'assigned_sessions' => $sessionsData,
                        // The paper the group sits, held as an ordinary
                        // assessment so it opens in the exam player and lands
                        // in the assessments tab and the results page like any
                        // other. Null until an instructor has generated one.
                        'practice_assessment_id' => $group->practiceExams()
                            ->whereNotNull('assessment_id')
                            ->latest('created_at')
                            ->value('assessment_id'),
                    ],
                ];
            });

        return $this->success(['items' => $memberships], 'Your active Smart Groups retrieved successfully');
    }

    /**
     * Mark an assigned remediation session as completed or review-in-progress for the student.
     */
    public function toggleSessionComplete(Request $request, \App\Models\MasteryGroup $group, \App\Models\CourseSession $session): JsonResponse
    {
        $student = $this->studentFor($request);

        $progress = \App\Models\StudentSessionProgress::query()
            ->firstOrNew([
                'student_id' => $student->id,
                'course_session_id' => $session->id,
            ]);

        $isCurrentlyCompleted = $progress->status === \App\Enums\StudentSessionStatus::COMPLETED;
        $newStatus = $isCurrentlyCompleted ? \App\Enums\StudentSessionStatus::AVAILABLE : \App\Enums\StudentSessionStatus::COMPLETED;

        $progress->status = $newStatus;
        $progress->completed_at = $newStatus === \App\Enums\StudentSessionStatus::COMPLETED ? now() : null;
        $progress->save();

        return $this->success([
            'session_id' => $session->id,
            'completed' => $newStatus === \App\Enums\StudentSessionStatus::COMPLETED,
            'completed_at' => $progress->completed_at?->toISOString(),
        ], 'Session progress updated successfully');
    }
}
