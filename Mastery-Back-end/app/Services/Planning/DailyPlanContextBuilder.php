<?php

namespace App\Services\Planning;

use App\Enums\AssessmentType;
use App\Enums\DailyPlanItemStatus;
use App\Enums\StudentSessionStatus;
use App\Models\Assessment;
use App\Models\CourseSession;
use App\Models\DailyPlan;
use App\Models\DailyPlanItem;
use App\Models\MasteryScore;
use App\Models\Student;
use App\Models\StudentSessionProgress;
use App\Models\Topic;
use App\Services\AI\QuestionBankTargetResolver;
use App\Services\LearningPathService;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

class DailyPlanContextBuilder
{
    public function __construct(
        private readonly DailyPlanPriorityEngine $priorityEngine,
        private readonly LearningPathService $learningPathService,
    ) {
    }

    /**
     * Build the normalized planning context for a target date.
     *
     * @return array<string, mixed>
     */
    public function build(Student $student, CarbonInterface|string|null $targetDate = null): array
    {
        $date = $targetDate ? Carbon::parse($targetDate)->toDateString() : now()->toDateString();
        $targetCarbon = Carbon::parse($date);

        $availableMinutes = $student->available_minutes_per_day !== null
            ? (int) $student->available_minutes_per_day
            : (int) config('daily_plan.default_daily_minutes', 120);
        $availableDays = $student->available_study_days ?: [
            'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'
        ];

        // 1. Gather previous plans, unfinished items, shifted items, and pinned items
        $unfinishedItems = $this->getUnfinishedItems($student, $date);
        $shiftedItems = $this->getShiftedItemsForDate($student, $date);
        $pinnedItems = $this->getActivePinnedItems($student);

        // 2. Gather eligible upcoming exams
        $exams = $this->getUpcomingExams($student, $targetCarbon);

        // Context skeleton for priority calculations
        $tempContext = [
            'date' => $date,
            'exams' => $exams,
        ];

        // 3. Gather eligible course sessions
        $sessions = $this->getEligibleSessions($student, $targetCarbon, $tempContext);

        // 4. Gather weak topics / low evaluations
        $weakMastery = $this->getWeakTopics($student);

        // 5. Gather last active information
        $lastActive = $this->getLastActiveSession($student);

        $rawContext = [
            'date' => $date,
            'student' => [
                'student_id' => $student->id,
                'available_minutes' => $availableMinutes,
                'available_days' => $availableDays,
            ],
            'sessions' => $sessions,
            'exams' => $exams,
            'unfinished_items' => $unfinishedItems,
            'shifted_items' => $shiftedItems,
            'pinned_items' => $pinnedItems,
            'weak_mastery' => $weakMastery,
            'last_active' => $lastActive,
        ];

        return $this->priorityEngine->compressPlanPriorities($rawContext);
    }

    /**
     * Unfinished items from previous plans.
     */
    private function getUnfinishedItems(Student $student, string $currentDate): array
    {
        $items = DailyPlanItem::query()
            ->whereHas('plan', fn ($q) => $q->where('student_id', $student->id)->where('plan_date', '<', $currentDate))
            ->where('status', DailyPlanItemStatus::PENDING->value)
            ->with(['plan', 'session'])
            ->get();

        return $items->map(function (DailyPlanItem $item) {
            return [
                'plan_item_id' => $item->id,
                'session_id' => $item->session_id,
                'topic_id' => $item->topic_id,
                'module_id' => $item->module_id,
                'activity_type' => $item->activity_type,
                'estimated_minutes' => $item->estimated_minutes,
                'priority' => 0, // Unfinished carries forward with high priority
                'status' => 'pending',
                'original_plan_date' => $item->plan?->plan_date?->toDateString(),
                'is_pinned' => $this->isInstructorPinned($item),
                'pinned_by' => $item->pinned_by,
                'pinned_at' => $item->pinned_at?->toIso8601String(),
            ];
        })->values()->all();
    }

    /**
     * Items that were explicitly shifted to the target date.
     */
    private function getShiftedItemsForDate(Student $student, string $currentDate): array
    {
        $items = DailyPlanItem::query()
            ->whereHas('plan', fn ($q) => $q->where('student_id', $student->id))
            ->where('shifted_to_date', $currentDate)
            ->whereIn('status', [DailyPlanItemStatus::SHIFTED->value, DailyPlanItemStatus::PENDING->value])
            ->get();

        return $items->map(function (DailyPlanItem $item) {
            return [
                'plan_item_id' => $item->id,
                'session_id' => $item->session_id,
                'topic_id' => $item->topic_id,
                'module_id' => $item->module_id,
                'activity_type' => $item->activity_type,
                'title' => $item->title,
                'notes' => $item->notes,
                'estimated_minutes' => $item->estimated_minutes,
                'priority' => $item->priority ?? 0,
                'status' => 'pending',
                'is_pinned' => $this->isInstructorPinned($item),
                'pinned_by' => $item->pinned_by,
                'pinned_at' => $item->pinned_at?->toIso8601String(),
            ];
        })->values()->all();
    }

    /**
     * Pinned items that have not yet been completed.
     *
     * Only a pin an instructor actually made counts. A row carrying is_pinned
     * with no pinned_by has nobody who can lift it: the student is refused both
     * skip and delete, and unpin is staff-only. Feeding such a row back into the
     * context is what let one stray pin reappear on every regenerated plan.
     */
    private function getActivePinnedItems(Student $student): array
    {
        $items = DailyPlanItem::query()
            ->whereHas('plan', fn ($q) => $q->where('student_id', $student->id))
            ->where('is_pinned', true)
            ->whereNotNull('pinned_by')
            ->where('status', '!=', DailyPlanItemStatus::COMPLETED->value)
            ->get();

        return $items->map(function (DailyPlanItem $item) {
            return [
                'plan_item_id' => $item->id,
                'session_id' => $item->session_id,
                'topic_id' => $item->topic_id,
                'module_id' => $item->module_id,
                'activity_type' => $item->activity_type,
                'estimated_minutes' => $item->estimated_minutes,
                'priority' => 0,
                'status' => 'pending',
                'is_pinned' => true,
                // Carried so a copy made for another day still names its author.
                'pinned_by' => $item->pinned_by,
                'pinned_at' => $item->pinned_at?->toIso8601String(),
            ];
        })->values()->all();
    }

    /**
     * A pin is only in force while the instructor who made it is on record.
     */
    private function isInstructorPinned(DailyPlanItem $item): bool
    {
        return (bool) $item->is_pinned && $item->pinned_by !== null;
    }

    /**
     * Upcoming scheduled exams for student.
     */
    private function getUpcomingExams(Student $student, Carbon $targetDate): array
    {
        // Find upcoming assessments that are graded, course exams, or final exams
        $exams = Assessment::query()
            ->where(function ($q) use ($targetDate) {
                $q->whereNotNull('due_at')
                  ->where('due_at', '>=', $targetDate->copy()->subDays(1))
                  ->where('due_at', '<=', $targetDate->copy()->addDays(35));
            })
            ->whereIn('type', [
                AssessmentType::COURSE_EXAM->value,
                AssessmentType::DIPLOMA_FINAL_EXAM->value,
                AssessmentType::GRADED->value,
                AssessmentType::SESSION_QUIZ->value,
            ])
            ->orderBy('due_at')
            ->limit(10)
            ->get();

        return $exams->map(function (Assessment $exam) use ($targetDate) {
            $priority = $this->priorityEngine->calculateExamPriority($targetDate, $exam->due_at);

            return [
                'exam_id' => $exam->id,
                'title' => $exam->title,
                'type' => $exam->type?->value ?? (string) $exam->type,
                'exam_date' => $exam->due_at?->toDateString(),
                'estimated_minutes' => (int) ($exam->duration_minutes ?: 60),
                'priority' => $priority,
            ];
        })->values()->all();
    }

    /**
     * Eligible sessions for student that are not completed.
     */
    private function getEligibleSessions(Student $student, Carbon $targetDate, array $context): array
    {
        $enrolledGroups = $student->groups()->where(function ($q) {
            $q->where('enrollments.status', 'active')->orWhereNull('enrollments.status');
        })->get();

        $completedSessionIds = StudentSessionProgress::query()
            ->where('student_id', $student->id)
            ->where('status', StudentSessionStatus::COMPLETED->value)
            ->pluck('course_session_id')
            ->all();

        $candidateSessions = [];

        foreach ($enrolledGroups as $group) {
            $sessions = $this->learningPathService->getCourseSessions($group, true);
            $sessionIds = $sessions->pluck('id');

            $groupSessions = \App\Models\GroupSession::query()
                ->where('group_id', $group->id)
                ->get()
                ->keyBy('course_session_id');

            $unlockCheckpointsMap = \App\Models\LearningCheckpoint::query()
                ->whereIn('unlocks_session_id', $sessionIds)
                ->get()
                ->groupBy('unlocks_session_id');

            $checkpointAssessmentIds = $unlockCheckpointsMap->flatten()->pluck('assessment_id')->unique()->filter()->all();
            $attemptsByAssessment = empty($checkpointAssessmentIds)
                ? collect()
                : \App\Models\Attempt::query()
                    ->where('student_id', $student->id)
                    ->whereIn('assessment_id', $checkpointAssessmentIds)
                    ->whereIn('state', ['submitted', 'graded'])
                    ->get()
                    ->groupBy('assessment_id');

            $preloadedContext = [
                'is_enrolled' => true,
                'group_sessions' => $groupSessions,
                'unlock_checkpoints_map' => $unlockCheckpointsMap,
                'attempts_by_assessment' => $attemptsByAssessment,
            ];

            foreach ($sessions as $session) {
                // Skip if already completed
                if (in_array($session->id, $completedSessionIds, true)) {
                    continue;
                }

                // Check access using preloaded context to eliminate N+1
                if (! $this->learningPathService->canAccessSession($student, $group, $session, $preloadedContext)) {
                    continue;
                }

                $primaryTopic = $session->topics->first();

                // If session_topics is unlinked, match via the course's academic node topic
                if (! $primaryTopic && $session->course) {
                    $diplomaNodeId = $session->course->academic_node_id;
                    if ($diplomaNodeId) {
                        $primaryTopic = Topic::query()
                            ->where('diploma_node_id', $diplomaNodeId)
                            ->first();
                    }
                }

                $moduleId = "1";
                if ($primaryTopic) {
                    try {
                        $target = app(QuestionBankTargetResolver::class)->forTopic($primaryTopic);
                        $moduleId = (string) $target->moduleId;
                    } catch (\Throwable $e) {
                        $moduleId = "1";
                    }
                }

                $topicName = $primaryTopic?->name ?? "Module {$moduleId} Session {$session->sequence}";
                $chatbotSessionId = $session->chatbot_session_id ?? "{$moduleId}_{$session->sequence}";

                // Calculate priority
                $priority = $this->priorityEngine->calculatePriority([
                    'session_id' => $session->id,
                    'topic_id' => $primaryTopic?->id,
                    'module_id' => $moduleId,
                    'activity_type' => 'practice',
                    'signal' => 'upcoming_session',
                ], $context);

                $candidateSessions[] = [
                    'session_id' => $session->id,
                    'chatbot_session_id' => $chatbotSessionId,
                    'module_id' => (string) $moduleId,
                    'topic_id' => $primaryTopic?->id,
                    'topic_name' => $topicName,
                    'activity_type' => 'practice',
                    'estimated_minutes' => 30,
                    'priority' => $priority,
                ];
            }
        }

        return $candidateSessions;
    }

    /**
     * Weak mastery topics for low evaluation prioritization.
     */
    private function getWeakTopics(Student $student): array
    {
        $enrolledGroups = $student->groups()->where(function ($q) {
            $q->where('enrollments.status', 'active')->orWhereNull('enrollments.status');
        })->get();

        $enrolledCourseIds = $enrolledGroups->pluck('course_id')->filter()->all();
        $academicNodeIds = $enrolledGroups->pluck('academic_node_id')->filter()->all();

        $enrolledTopicIds = \App\Models\SessionTopic::whereHas('session', function ($q) use ($enrolledCourseIds, $academicNodeIds) {
            $q->whereIn('course_id', $enrolledCourseIds)
              ->orWhereHas('course', fn ($cq) => $cq->whereIn('academic_node_id', $academicNodeIds));
        })->pluck('topic_id')->unique()->all();

        if (! empty($academicNodeIds)) {
            $nodeTopicIds = \App\Models\Topic::whereIn('diploma_node_id', $academicNodeIds)->pluck('id')->all();
            $enrolledTopicIds = array_unique(array_merge($enrolledTopicIds, $nodeTopicIds));
        }

        return $student->masteryScores()
            ->where('score', '<', 70)
            ->when(! empty($enrolledTopicIds), fn ($q) => $q->whereIn('topic_id', $enrolledTopicIds))
            ->with('topic')
            ->orderBy('score')
            ->limit(5)
            ->get()
            ->map(function (MasteryScore $score) {
                return [
                    'topic_id' => $score->topic_id,
                    'topic_name' => $score->topic?->name,
                    'score' => (float) $score->score,
                    'priority' => 1, // Low evaluation priority
                ];
            })->values()->all();
    }

    /**
     * Last active information for the student.
     */
    private function getLastActiveSession(Student $student): ?array
    {
        $progress = StudentSessionProgress::query()
            ->where('student_id', $student->id)
            ->whereNotNull('last_watched_at')
            ->latest('last_watched_at')
            ->first();

        if (! $progress) {
            return null;
        }

        return [
            'session_id' => $progress->course_session_id,
            'last_watched_at' => $progress->last_watched_at?->toIso8601String(),
            'priority' => 2, // Last active priority
        ];
    }
}
