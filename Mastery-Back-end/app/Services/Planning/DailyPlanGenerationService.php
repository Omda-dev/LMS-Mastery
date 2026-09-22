<?php

namespace App\Services\Planning;

use App\Actions\Planning\AttachAiPracticeSets;
use App\Enums\DailyPlanItemStatus;
use App\Models\CourseSession;
use App\Models\DailyPlan;
use App\Models\DailyPlanItem;
use App\Models\Student;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class DailyPlanGenerationService
{
    public function __construct(
        private readonly DailyPlanContextBuilder $contextBuilder,
        private readonly DailyPlanPriorityEngine $priorityEngine,
        private readonly DailyPlanAiClient $aiClient,
        private readonly DailyPlanValidator $validator,
        private readonly AttachAiPracticeSets $practiceSets,
    ) {
    }

    /**
     * Generate or retrieve today's daily plan for a student.
     */
    public function getOrCreateForDate(Student $student, CarbonInterface|string|null $targetDate = null): DailyPlan
    {
        $date = $targetDate ? Carbon::parse($targetDate)->toDateString() : now()->toDateString();

        $existing = DailyPlan::query()
            ->where('student_id', $student->id)
            ->where('plan_date', $date)
            ->with(['items.session'])
            ->first();

        if ($existing) {
            $shiftedItems = DailyPlanItem::query()
                ->whereHas('plan', fn ($q) => $q->where('student_id', $student->id))
                ->where('plan_id', '!=', $existing->id)
                ->where('status', DailyPlanItemStatus::SHIFTED->value)
                ->whereDate('shifted_to_date', $date)
                ->get();

            if ($shiftedItems->isNotEmpty()) {
                $existingSessionIds = $existing->items->pluck('session_id')->filter()->all();
                $existingTitles = $existing->items->pluck('title')->filter()->all();

                $hasUnmerged = $shiftedItems->contains(function ($item) use ($existingSessionIds, $existingTitles) {
                    if ($item->session_id) {
                        return ! in_array($item->session_id, $existingSessionIds, true);
                    }
                    if ($item->title) {
                        return ! in_array($item->title, $existingTitles, true);
                    }
                    return true;
                });

                if ($hasUnmerged) {
                    return $this->generateForDate($student, $date, forceRegenerate: true);
                }
            }

            return $existing;
        }

        return $this->generateForDate($student, $date, forceRegenerate: false);
    }

    /**
     * Generate a Daily Plan for ONE target date only.
     */
    public function generateForDate(
        Student $student,
        CarbonInterface|string|null $targetDate = null,
        bool $forceRegenerate = false,
        ?int $customCapacity = null
    ): DailyPlan {
        $date = $targetDate ? Carbon::parse($targetDate)->toDateString() : now()->toDateString();
        $capacity = $customCapacity ?: ($student->available_minutes_per_day !== null
            ? (int) $student->available_minutes_per_day
            : (int) config('daily_plan.default_daily_minutes', 120));

        // Check for existing plan and preserved items
        $existingPlan = DailyPlan::query()
            ->where('student_id', $student->id)
            ->where('plan_date', $date)
            ->first();

        $preservedMinutes = 0;
        $preservedSessionIds = [];
        if ($existingPlan) {
            $preservedItems = DailyPlanItem::query()
                ->where('plan_id', $existingPlan->id)
                ->where(function ($q) {
                    $q->whereIn('status', [
                        DailyPlanItemStatus::COMPLETED->value,
                        DailyPlanItemStatus::SKIPPED->value,
                        DailyPlanItemStatus::SHIFTED->value,
                    ])->orWhere('is_pinned', true);
                })
                ->get();

            // Single-count each preserved item once (even if both pinned and completed/skipped/shifted)
            $preservedMinutes = (int) $preservedItems->sum('estimated_minutes');
            $preservedSessionIds = $preservedItems->pluck('session_id')->filter()->map(fn ($id) => (string) $id)->all();
        }

        $remainingCapacity = max(0, $capacity - $preservedMinutes);

        // 1. Build today's normalized planning context
        $context = $this->contextBuilder->build($student, $date);

        // 2. Attempt AI generation if enabled and there is remaining capacity
        $selectedItems = null;
        $aiRationale = null;
        $priorityBudgets = null;
        // Held until the plan exists, since the questions are attached to it.
        $practiceSets = [];

        if ($remainingCapacity <= 0) {
            $selectedItems = [];
        } else {
            $aiPayload = $this->aiClient->generate($context);

            if ($aiPayload !== null) {
                // Kept whether or not the item list validates. Unlike the
                // rationale, these questions do not describe the plan — they
                // are practice generated for this student's day, and are just
                // as useful behind a deterministic plan as behind an accepted
                // one. Discarding them with a rejected item list left Practice
                // empty for a student whose plan had simply been rebuilt.
                $sets = $aiPayload['priority_practice_sets'] ?? null;
                $practiceSets = is_array($sets) ? $sets : [];

                $validation = $this->validator->validate($aiPayload, $student, $date, $context);

                // The validator already dropped whatever it refused, so what is
                // left is a clean plan even when something else was thrown out.
                // Requiring the whole payload to be faultless meant one invented
                // session id — which the planner emits often — took a perfectly
                // good three-item day down with it, and the student got the
                // one-item deterministic fallback instead.
                if (! empty($validation['items'])) {
                    if ($validation['errors'] !== []) {
                        Log::info('DailyPlanGenerationService: kept the AI plan without the items it refused', [
                            'kept' => count($validation['items']),
                            'errors' => $validation['errors'],
                        ]);
                    }

                    $aiItems = [];
                    $accumulated = 0;
                    foreach ($validation['items'] as $it) {
                        $sid = ! empty($it['session_id']) ? (string) $it['session_id'] : null;
                        if ($sid && in_array($sid, $preservedSessionIds, true)) {
                            continue;
                        }
                        $dur = (int) ($it['estimated_minutes'] ?? 30);
                        if ($accumulated + $dur <= $remainingCapacity || ! empty($it['is_pinned'])) {
                            $aiItems[] = $it;
                            $accumulated += $dur;
                        }
                    }
                    $selectedItems = $aiItems;

                    // Kept alongside the items that survived, which is the plan
                    // the student will actually see.
                    $rationale = trim((string) (
                        $aiPayload['ai_planning_rationale'] ?? $aiPayload['reasoning_summary'] ?? ''
                    ));
                    $aiRationale = $rationale !== '' ? $rationale : null;

                    $budgets = $aiPayload['priority_time_budgets'] ?? null;
                    $priorityBudgets = is_array($budgets) && $budgets !== [] ? $budgets : null;
                } else {
                    Log::warning('DailyPlanGenerationService: nothing in the AI response survived validation, using deterministic fallback', [
                        'errors' => $validation['errors'],
                    ]);
                }
            }

            // 3. Fallback: Deterministic selection if AI is disabled, failed, or invalid
            if ($selectedItems === null) {
                $selectedItems = $this->generateDeterministicPlanItems($context, $remainingCapacity, $preservedSessionIds);
            }
        }

        // 4. Authoritatively persist the plan and items
        return DB::transaction(function () use ($student, $date, $capacity, $selectedItems, $aiRationale, $priorityBudgets, $practiceSets) {
            $plan = DailyPlan::query()->firstOrNew([
                'student_id' => $student->id,
                'plan_date' => $date,
            ]);

            $plan->capacity_minutes = $capacity;
            $plan->status = 'active';
            $plan->ai_rationale = $aiRationale;
            $plan->priority_budgets = $priorityBudgets;

            // Handle regeneration: clear existing pending items that are not pinned,
            // while preserving completed, skipped, or pinned items
            if ($plan->exists) {
                DailyPlanItem::query()
                    ->where('plan_id', $plan->id)
                    ->where('status', DailyPlanItemStatus::PENDING->value)
                    ->where('is_pinned', false)
                    ->delete();
            } else {
                $plan->save();
            }

            // Persist the items
            foreach ($selectedItems as $item) {
                // If this session is already pinned or preserved on this plan, keep existing record
                if (! empty($item['session_id'])) {
                    $existingItem = DailyPlanItem::query()
                        ->where('plan_id', $plan->id)
                        ->where('session_id', $item['session_id'])
                        ->first();

                    if ($existingItem) {
                        // Don't duplicate item
                        continue;
                    }
                }

                DailyPlanItem::query()->create([
                    'plan_id' => $plan->id,
                    'session_id' => $item['session_id'] ?? null,
                    'topic_id' => $item['topic_id'] ?? null,
                    'module_id' => $item['module_id'] ?? null,
                    'scheduled_date' => $date,
                    'activity_type' => $item['activity_type'] ?? 'practice',
                    'title' => $item['title'] ?? null,
                    'notes' => $item['notes'] ?? null,
                    'priority' => $item['priority'] ?? null,
                    'estimated_minutes' => $item['estimated_minutes'] ?? 30,
                    'status' => DailyPlanItemStatus::PENDING->value,
                    'is_pinned' => (bool) ($item['is_pinned'] ?? false),
                    'pinned_by' => $item['pinned_by'] ?? null,
                    'pinned_at' => $item['pinned_at'] ?? null,
                ]);
            }

            // The day's practice, attached to the plan that now exists. Without
            // this the questions the planner generated are written and then
            // orphaned, and Practice opens empty on a plan that named one.
            if ($practiceSets !== []) {
                $this->practiceSets->handle($plan, $practiceSets, $student->user_id ?? null);
            }

            // Recalculate total minutes based on all saved items (preserved + newly generated)
            $actualTotal = (int) $plan->items()->sum('estimated_minutes');
            $plan->update(['total_minutes' => $actualTotal]);

            return $plan->fresh()->loadMissing(['items.session']);
        });
    }

    /**
     * Deterministic plan item generation based on authoritative priority and capacity.
     *
     * @param array<string, mixed> $context
     * @param array<int, string> $excludeSessionIds
     * @return array<int, array<string, mixed>>
     */
    public function generateDeterministicPlanItems(array $context, int $capacity, array $excludeSessionIds = []): array
    {
        if ($capacity <= 0) {
            return [];
        }

        $candidates = [];

        // 1. Pinned items MUST be scheduled
        foreach ($context['pinned_items'] ?? [] as $pinned) {
            $sessionId = $pinned['session_id'] ?? null;
            if ($sessionId && in_array((string) $sessionId, $excludeSessionIds, true)) {
                continue;
            }

            $candidates[] = [
                'session_id' => $sessionId,
                'topic_id' => $pinned['topic_id'] ?? null,
                'module_id' => $pinned['module_id'] ?? null,
                'activity_type' => $pinned['activity_type'] ?? 'practice',
                'estimated_minutes' => (int) ($pinned['estimated_minutes'] ?? 30),
                'priority' => 0,
                'is_pinned' => true,
                // A copy made for a later day keeps the instructor who pinned it,
                // so it can be unpinned like the original rather than outliving it.
                'pinned_by' => $pinned['pinned_by'] ?? null,
                'pinned_at' => $pinned['pinned_at'] ?? null,
                'is_unfinished' => false,
                'sort_weight' => -100, // Top priority
            ];
        }

        // 2. Unfinished items from previous days
        foreach ($context['unfinished_items'] ?? [] as $unfinished) {
            $sessionId = $unfinished['session_id'] ?? null;
            if ($sessionId && (in_array((string) $sessionId, $excludeSessionIds, true) || $this->containsSession($candidates, $sessionId))) {
                continue;
            }

            $candidates[] = [
                'session_id' => $sessionId,
                'topic_id' => $unfinished['topic_id'] ?? null,
                'module_id' => $unfinished['module_id'] ?? null,
                'activity_type' => $unfinished['activity_type'] ?? 'practice',
                'title' => $unfinished['title'] ?? null,
                'notes' => $unfinished['notes'] ?? null,
                'estimated_minutes' => (int) ($unfinished['estimated_minutes'] ?? 30),
                'priority' => 0,
                'is_pinned' => (bool) ($unfinished['is_pinned'] ?? false),
                'pinned_by' => $unfinished['pinned_by'] ?? null,
                'pinned_at' => $unfinished['pinned_at'] ?? null,
                'is_unfinished' => true,
                'sort_weight' => -50,
            ];
        }

        // 3. Shifted items for today
        foreach ($context['shifted_items'] ?? [] as $shifted) {
            $sessionId = $shifted['session_id'] ?? null;
            if ($sessionId && (in_array((string) $sessionId, $excludeSessionIds, true) || $this->containsSession($candidates, $sessionId))) {
                continue;
            }

            $candidates[] = [
                'session_id' => $sessionId,
                'topic_id' => $shifted['topic_id'] ?? null,
                'module_id' => $shifted['module_id'] ?? null,
                'activity_type' => $shifted['activity_type'] ?? 'practice',
                'title' => $shifted['title'] ?? null,
                'notes' => $shifted['notes'] ?? null,
                'estimated_minutes' => (int) ($shifted['estimated_minutes'] ?? 30),
                'priority' => $shifted['priority'] ?? 0,
                'is_pinned' => (bool) ($shifted['is_pinned'] ?? false),
                'pinned_by' => $shifted['pinned_by'] ?? null,
                'pinned_at' => $shifted['pinned_at'] ?? null,
                'is_unfinished' => false,
                'sort_weight' => -25,
            ];
        }

        // 4. Eligible sessions from learning path
        foreach ($context['sessions'] ?? [] as $session) {
            $sessionId = $session['session_id'] ?? null;
            if ($sessionId && (in_array((string) $sessionId, $excludeSessionIds, true) || $this->containsSession($candidates, $sessionId))) {
                continue;
            }

            $priority = $session['priority'] ?? null;
            $priorityWeight = $priority !== null ? (int) $priority * 10 : 99;

            $candidates[] = [
                'session_id' => $sessionId,
                'topic_id' => $session['topic_id'] ?? null,
                'module_id' => $session['module_id'] ?? null,
                'activity_type' => $session['activity_type'] ?? 'practice',
                'estimated_minutes' => (int) ($session['estimated_minutes'] ?? 30),
                'priority' => $priority,
                'is_pinned' => false,
                'is_unfinished' => false,
                'sort_weight' => $priorityWeight,
            ];
        }

        // Deterministic sort: sort_weight ascending, then priority ascending, then session_id ascending
        usort($candidates, function ($a, $b) {
            if ($a['sort_weight'] !== $b['sort_weight']) {
                return $a['sort_weight'] <=> $b['sort_weight'];
            }

            $pA = $a['priority'] ?? 99;
            $pB = $b['priority'] ?? 99;
            if ($pA !== $pB) {
                return $pA <=> $pB;
            }

            return strcmp((string) ($a['session_id'] ?? ''), (string) ($b['session_id'] ?? ''));
        });

        // Pack into capacity
        $packed = [];
        $accumulatedMinutes = 0;

        foreach ($candidates as $candidate) {
            $itemDuration = $candidate['estimated_minutes'];

            // Pinned items must always be included (or take whatever room exists)
            if ($candidate['is_pinned'] || ($accumulatedMinutes + $itemDuration <= $capacity)) {
                $packed[] = [
                    'session_id' => $candidate['session_id'],
                    // Carried here too: without it a deterministic plan reaches
                    // the student with no topic, and Practice cannot filter.
                    'topic_id' => $candidate['topic_id'] ?? null,
                    'module_id' => $candidate['module_id'],
                    'activity_type' => $candidate['activity_type'],
                    'priority' => $candidate['priority'],
                    'estimated_minutes' => $itemDuration,
                    'is_pinned' => $candidate['is_pinned'],
                    'pinned_by' => $candidate['pinned_by'] ?? null,
                    'pinned_at' => $candidate['pinned_at'] ?? null,
                    'status' => 'pending',
                ];
                $accumulatedMinutes += $itemDuration;
            }
        }

        return $packed;
    }

    private function containsSession(array $candidates, mixed $sessionId): bool
    {
        foreach ($candidates as $c) {
            if (! empty($c['session_id']) && (string) $c['session_id'] === (string) $sessionId) {
                return true;
            }
        }

        return false;
    }
}
