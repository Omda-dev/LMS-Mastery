<?php

namespace App\Http\Controllers\Api\AI;

use App\Enums\QuestionDifficulty;
use App\Enums\QuestionSource;
use App\Enums\QuestionStatus;
use App\Enums\QuestionType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\AI\StoreAiDailyPlanRequest;
use App\Models\CourseSession;
use App\Models\DailyPlan;
use App\Models\DailyPlanItem;
use App\Models\Question;
use App\Models\Student;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AiDailyPlanController extends Controller
{
    public function store(StoreAiDailyPlanRequest $request): JsonResponse
    {
        $targetDate = $request->validated('plan_date')
            ?: $request->validated('target_date')
            ?: $request->validated('date')
            ?: now()->toDateString();
        $dateStr = Carbon::parse($targetDate)->toDateString();

        $studentId = $request->validated('student_id');
        $student = null;
        if ($studentId) {
            if (Str::isUuid($studentId)) {
                $student = Student::query()->where('id', $studentId)->first();
            } elseif (is_numeric($studentId)) {
                $student = Student::query()->where('user_id', (int) $studentId)->first();
            }
        }

        if (! $student) {
            return $this->error('The provided student_id does not exist or is invalid.', 422);
        }

        $capacity = (int) ($request->validated('capacity_minutes') ?: $student->available_minutes_per_day ?: 240);
        $rawItems = $request->validated('items') ?: $request->validated('schedule') ?: [];

        // Pre-validate all session_ids before opening transaction
        foreach ($rawItems as $item) {
            $rawSessionId = $item['session_id'] ?? null;
            if ($rawSessionId !== null && $rawSessionId !== '') {
                $exists = false;
                if (Str::isUuid($rawSessionId)) {
                    $exists = CourseSession::query()->where('id', $rawSessionId)->exists();
                } else {
                    $exists = CourseSession::query()->where('crm_external_id', (string) $rawSessionId)->exists();
                }

                if (! $exists) {
                    return $this->error("The session_id '{$rawSessionId}' could not be resolved to a valid course session.", 422);
                }
            }
        }

        return DB::transaction(function () use ($request, $student, $dateStr, $capacity, $rawItems) {
            $plan = DailyPlan::query()->firstOrNew([
                'student_id' => $student->id,
                'plan_date' => $dateStr,
            ]);

            $plan->capacity_minutes = $capacity;
            $plan->status = 'active';

            $savedItems = [];
            $totalMinutes = 0;

            // Clear non-pinned pending items on regenerate
            if ($plan->exists) {
                DailyPlanItem::query()
                    ->where('plan_id', $plan->id)
                    ->where('is_pinned', false)
                    ->where('status', 'pending')
                    ->delete();
            } else {
                $plan->save();
            }

            foreach ($rawItems as $idx => $item) {
                $rawSessionId = $item['session_id'] ?? null;
                $resolvedSessionId = null;

                if ($rawSessionId) {
                    if (Str::isUuid($rawSessionId)) {
                        $resolvedSessionId = $rawSessionId;
                    } else {
                        // Lookup CourseSession by crm_external_id (e.g. '1_1', '1_2')
                        $cs = CourseSession::query()
                            ->where('crm_external_id', (string) $rawSessionId)
                            ->first();
                        $resolvedSessionId = $cs?->id;
                    }
                }

                $rawModuleId = $item['module_id'] ?? null;
                $moduleId = is_numeric($rawModuleId) ? (int) $rawModuleId : null;

                $duration = (int) ($item['estimated_minutes'] ?? $item['duration_minutes'] ?? 30);
                $activityType = (string) ($item['activity_type'] ?? 'practice');
                $priority = isset($item['priority']) && in_array((int) $item['priority'], [0, 1, 2], true)
                    ? (int) $item['priority']
                    : 1;

                $planItem = DailyPlanItem::create([
                    'plan_id' => $plan->id,
                    'session_id' => $resolvedSessionId,
                    'module_id' => $moduleId,
                    'scheduled_date' => $dateStr,
                    'activity_type' => $activityType,
                    'priority' => $priority,
                    'estimated_minutes' => $duration,
                    'status' => 'pending',
                    'is_pinned' => false,
                ]);

                $totalMinutes += $duration;
                $savedItems[] = $planItem;
            }

            $plan->total_minutes = $totalMinutes;
            $plan->save();

            // Import any attached practice set questions
            $importedQuestionsCount = 0;
            // Collected so each one can be attached to this plan below. Without
            // that link they are unreachable: they are stored as drafts, and a
            // draft is only safe to show when it was assigned to this student.
            $practiceAttachments = [];
            $practiceSets = $request->validated('priority_practice_sets', []);
            foreach ($practiceSets as $pSet) {
                $setPriority = isset($pSet['priority']) ? (int) $pSet['priority'] : null;
                $position = 0;
                $qs = $pSet['questions'] ?? [];
                foreach ($qs as $q) {
                    $aiQuestionId = $q['ai_question_id'] ?? $q['id'] ?? (string) Str::uuid();
                    $rawType = strtolower((string) ($q['question_type'] ?? $q['type'] ?? 'single_choice'));
                    $type = match ($rawType) {
                        'mcq', 'single_choice' => QuestionType::SINGLE_CHOICE->value,
                        'multiple_response' => QuestionType::MULTIPLE_RESPONSE->value,
                        'true_false' => QuestionType::TRUE_FALSE->value,
                        'code', 'coding' => QuestionType::CODE->value,
                        default => QuestionType::SINGLE_CHOICE->value,
                    };

                    $answer = $q['correct_answer'] ?? $q['answer'] ?? null;
                    $correctAnswer = is_array($answer) ? $answer : ['correct' => $answer];

                    $question = Question::updateOrCreate(
                        ['ai_question_id' => $aiQuestionId],
                        [
                            'content' => $q['question_text'],
                            'type' => $type,
                            'difficulty' => QuestionDifficulty::MEDIUM->value,
                            'options' => $q['options'] ?? null,
                            'correct_answer' => $correctAnswer,
                            'explanation' => $q['explanation'] ?? null,
                            'mark' => 1.0,
                            'default_points' => 1.0,
                            'source' => QuestionSource::AI->value,
                            'status' => QuestionStatus::DRAFT->value,
                            'language' => 'en',
                            'created_by' => $request->user()?->id,
                        ]
                    );

                    $practiceAttachments[$question->id] = [
                        'priority' => $setPriority,
                        'position' => $position++,
                    ];
                    $importedQuestionsCount++;
                }
            }

            if ($practiceAttachments !== []) {
                // sync rather than attach: re-sending a day's plan replaces its
                // practice set instead of stacking a second copy onto it.
                $plan->practiceQuestions()->sync($practiceAttachments);
            }

            return $this->success([
                'plan_id' => $plan->id,
                'plan_date' => $plan->plan_date?->toDateString(),
                'capacity_minutes' => $plan->capacity_minutes,
                'total_minutes' => $plan->total_minutes,
                'items_count' => count($savedItems),
                'practice_questions_imported' => $importedQuestionsCount,
            ], 'Daily plan and associated items saved successfully', 201);
        });
    }
}
