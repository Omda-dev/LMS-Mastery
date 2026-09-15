<?php

namespace App\Services\Planning;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

class DailyPlanPriorityEngine
{
    /**
     * Calculate priority for an exam based on the target date and exam date.
     *
     * Exam within 7 days: priority = 0
     * Exam within 8–14 days: priority = 1
     * Exam within 15–21 days: priority = 2
     * Exam more than 21 days away: priority = null
     */
    public function calculateExamPriority(CarbonInterface|string|null $targetDate, CarbonInterface|string|null $examDate): ?int
    {
        if ($examDate === null || $targetDate === null) {
            return null;
        }

        $target = Carbon::parse($targetDate)->startOfDay();
        $exam = Carbon::parse($examDate)->startOfDay();

        // If exam is in the past, it's overdue or today
        if ($exam->lt($target)) {
            return 0;
        }

        $days = (int) $target->diffInDays($exam, false);

        if ($days <= 7) {
            return 0;
        }

        if ($days <= 14) {
            return 1;
        }

        if ($days <= 21) {
            return 2;
        }

        return null;
    }

    /**
     * Calculate priority when there is no scheduled/upcoming exam in the context.
     *
     * Upcoming Session: priority = 0
     * Low Evaluation:   priority = 1
     * Last Active:      priority = 2
     * No Upcoming Session: priority = null
     */
    public function calculateNoExamPriority(string $signal): ?int
    {
        return match (strtolower(trim($signal))) {
            'upcoming_session', 'session' => 0,
            'low_evaluation', 'evaluation', 'weak_topic', 'low_score' => 1,
            'last_active', 'inactive' => 2,
            default => null,
        };
    }

    /**
     * Determine authoritative priority for a candidate item given the planning context.
     *
     * @param array<string, mixed> $candidate
     * @param array<string, mixed> $context
     */
    public function calculatePriority(array $candidate, array $context = []): ?int
    {
        // 1. Pinned items always take priority 0
        if (! empty($candidate['is_pinned'])) {
            return 0;
        }

        $targetDate = isset($context['date']) ? Carbon::parse($context['date']) : now();

        // 2. If candidate is directly an exam or tied to a scheduled exam
        $examDate = $candidate['exam_date'] ?? $candidate['due_at'] ?? null;
        if ($examDate !== null) {
            return $this->calculateExamPriority($targetDate, $examDate);
        }

        // 3. Check if there are scheduled upcoming exams in the context affecting this topic/module
        $hasScheduledExam = false;
        $closestExamPriority = null;

        if (! empty($context['exams'])) {
            foreach ($context['exams'] as $exam) {
                $eDate = $exam['exam_date'] ?? $exam['due_at'] ?? null;
                if (! $eDate) {
                    continue;
                }

                $p = $this->calculateExamPriority($targetDate, $eDate);
                if ($p !== null) {
                    $hasScheduledExam = true;
                    // Check if candidate matches exam module or topic
                    $matchesTopic = ! empty($candidate['topic_id']) && ! empty($exam['topic_id']) && (int) $candidate['topic_id'] === (int) $exam['topic_id'];
                    $matchesModule = ! empty($candidate['module_id']) && ! empty($exam['module_id']) && (int) $candidate['module_id'] === (int) $exam['module_id'];

                    if ($matchesTopic || $matchesModule) {
                        if ($closestExamPriority === null || $p < $closestExamPriority) {
                            $closestExamPriority = $p;
                        }
                    }
                }
            }
        }

        // If this candidate is tied to an upcoming exam within 21 days, inherit exam priority
        if ($closestExamPriority !== null) {
            return $closestExamPriority;
        }

        // 4. If an upcoming exam exists anywhere in context (within 21 days), candidates not tied to it
        // take their regular signal priority if applicable
        $signal = $candidate['signal'] ?? $candidate['type'] ?? $candidate['activity_type'] ?? null;

        // Unfinished items carry forward with high priority
        if (! empty($candidate['is_unfinished'])) {
            return 0;
        }

        if ($signal !== null) {
            $noExamPriority = $this->calculateNoExamPriority($signal);
            if ($noExamPriority !== null) {
                return $noExamPriority;
            }
        }

        // Default based on activity type if specified
        $activityType = $candidate['activity_type'] ?? null;
        if ($activityType === 'session') {
            return 0;
        }

        return null;
    }
}
