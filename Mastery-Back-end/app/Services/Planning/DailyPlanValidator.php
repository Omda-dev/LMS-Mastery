<?php

namespace App\Services\Planning;

use App\Models\CourseSession;
use App\Models\Module;
use App\Models\Student;
use Illuminate\Support\Str;

class DailyPlanValidator
{
    /**
     * Validate an AI or candidate plan payload against authoritative backend rules.
     *
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $context
     * @return array{valid: bool, items: array<int, array<string, mixed>>, total_minutes: int, errors: array<int, string>}
     */
    public function validate(array $payload, Student $student, string $targetDate, array $context): array
    {
        $errors = [];
        $validatedItems = [];
        $totalMinutes = 0;
        $capacity = $student->available_minutes_per_day !== null
            ? (int) $student->available_minutes_per_day
            : (int) config('daily_plan.default_daily_minutes', 120);

        // 1. Date check
        $planDate = $payload['date'] ?? null;
        if ($planDate !== $targetDate) {
            $errors[] = "Plan date '{$planDate}' does not match target date '{$targetDate}'.";
        }

        $items = $payload['items'] ?? [];
        if (! is_array($items)) {
            return [
                'valid' => false,
                'items' => [],
                'total_minutes' => 0,
                'errors' => ['Items must be an array.'],
            ];
        }

        // Build lookup sets from context
        $eligibleSessionIds = [];
        foreach ($context['sessions'] ?? [] as $s) {
            if (! empty($s['session_id'])) {
                $eligibleSessionIds[(string) $s['session_id']] = $s;
            }
        }
        foreach ($context['unfinished_items'] ?? [] as $u) {
            if (! empty($u['session_id'])) {
                $eligibleSessionIds[(string) $u['session_id']] = $u;
            }
        }
        foreach ($context['pinned_items'] ?? [] as $p) {
            if (! empty($p['session_id'])) {
                $eligibleSessionIds[(string) $p['session_id']] = $p;
            }
        }
        foreach ($context['shifted_items'] ?? [] as $sh) {
            if (! empty($sh['session_id'])) {
                $eligibleSessionIds[(string) $sh['session_id']] = $sh;
            }
        }

        $pinnedLookup = [];
        foreach ($context['pinned_items'] ?? [] as $p) {
            $key = (string) ($p['session_id'] ?? $p['plan_item_id'] ?? '');
            if ($key !== '') {
                $pinnedLookup[$key] = $p;
            }
        }

        $seenSessions = [];

        foreach ($items as $idx => $item) {
            if (! is_array($item)) {
                $errors[] = "Item at index {$idx} must be an object.";
                continue;
            }

            $sessionId = $item['session_id'] ?? null;
            $moduleId = $item['module_id'] ?? null;
            $estimatedMinutes = (int) ($item['estimated_minutes'] ?? $item['duration_minutes'] ?? 30);
            $activityType = (string) ($item['activity_type'] ?? 'practice');
            $title = trim((string) ($item['title'] ?? ''));
            $title = $title !== '' ? mb_substr($title, 0, 255) : null;
            $notes = trim((string) ($item['notes'] ?? $item['reason'] ?? ''));
            $notes = $notes !== '' ? $notes : null;

            // Validate estimated duration
            if ($estimatedMinutes <= 0 || $estimatedMinutes > 480) {
                $errors[] = "Invalid duration {$estimatedMinutes} at index {$idx}.";
                continue;
            }

            // Validate session_id
            if ($sessionId !== null) {
                $sessionKey = (string) $sessionId;

                // Check for duplicates
                if (isset($seenSessions[$sessionKey])) {
                    $errors[] = "Duplicate session_id {$sessionId} at index {$idx}.";
                    continue;
                }
                $seenSessions[$sessionKey] = true;

                // AI cannot invent session IDs: must exist in eligible context.
                //
                // An invented id costs the item its session, not its life. The
                // planner's prompt carries a worked JSON example whose session_id
                // is the literal "1", and the model copies it whenever it is not
                // firmly grounded, so whole plans were being thrown away over a
                // field the item did not need: everything below already knows how
                // to anchor an item by topic alone. Dropping only the reference
                // keeps a plan the student can act on, and an item that names no
                // usable topic either is still refused further down.
                if (! isset($eligibleSessionIds[$sessionKey])) {
                    $errors[] = "Session ID '{$sessionId}' at index {$idx} is not eligible for student {$student->id}; kept the item anchored to its topic instead.";
                    $sessionId = null;
                }
            }

            // Validate module_id if present
            if ($moduleId !== null && (! is_numeric($moduleId) || (int) $moduleId <= 0)) {
                $errors[] = "Invalid module_id '{$moduleId}' at index {$idx}.";
                continue;
            }

            // Authoritative priority from context or DB rules (AI cannot override)
            $authoritativePriority = null;
            if ($sessionId !== null && isset($eligibleSessionIds[(string) $sessionId])) {
                $authoritativePriority = $eligibleSessionIds[(string) $sessionId]['priority'] ?? null;
            }
            if ($authoritativePriority === null && isset($item['priority']) && in_array((int) $item['priority'], [0, 1, 2], true)) {
                $authoritativePriority = (int) $item['priority'];
            }

            // Authoritative pinned state: AI cannot set or remove pinned state
            $isPinned = false;
            $pinnedBy = null;
            $pinnedAt = null;
            if ($sessionId !== null && isset($pinnedLookup[(string) $sessionId])) {
                $isPinned = true;
                // The author travels with the pin. A pinned row with no author
                // cannot be lifted by anyone, since skip and delete are refused
                // for the student and unpin is staff-only.
                $pinnedBy = $pinnedLookup[(string) $sessionId]['pinned_by'] ?? null;
                $pinnedAt = $pinnedLookup[(string) $sessionId]['pinned_at'] ?? null;
            }

            // The topic comes from the context the backend built, or resolves
            // from weak mastery/topic name for standalone practice items.
            $topicId = null;
            if ($sessionId !== null && isset($eligibleSessionIds[(string) $sessionId])) {
                $topicId = $eligibleSessionIds[(string) $sessionId]['topic_id'] ?? null;
            } elseif (! empty($item['topic_id']) && Str::isUuid($item['topic_id'])) {
                $topicId = $item['topic_id'];
            } elseif ($title) {
                $clean = fn (string $s) => preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($s));
                $targetClean = $clean($title);

                $matchedTopic = collect($context['weak_mastery'] ?? [])->first(function ($t) use ($clean, $targetClean, $title) {
                    $name = $t['topic_name'] ?? '';
                    return $name === $title || $clean($name) === $targetClean;
                });

                if ($matchedTopic) {
                    $topicId = $matchedTopic['topic_id'] ?? null;
                } else {
                    $normalizedTitle = preg_replace('/[\x{2010}-\x{2015}\x{2212}]/u', '-', $title);
                    $topicId = \App\Models\Topic::query()
                        ->where('name', $title)
                        ->orWhere('name', $normalizedTitle)
                        ->value('id');

                    if (! $topicId) {
                        $allTopics = \App\Models\Topic::query()->get(['id', 'name']);
                        $topicId = $allTopics->first(fn ($t) => $clean($t->name) === $targetClean)?->id;
                    }
                }
            }

            // Every item must be anchored to something the backend put in the
            // context: an eligible session, or a topic that resolved above. An
            // item with neither names no work — it reaches the student as a
            // duration with a heading, and "Open" leads nowhere. Filler that
            // exactly fills the day's capacity is the usual shape of it, and it
            // used to pass because the session checks above are skipped
            // entirely when session_id is null.
            if ($sessionId === null && $topicId === null) {
                $errors[] = "Item at index {$idx} names neither an eligible session nor a known topic.";
                continue;
            }

            $totalMinutes += $estimatedMinutes;

            $validatedItems[] = [
                'session_id' => $sessionId,
                'topic_id' => $topicId,
                // Kept so the student sees what the item is, not just how long
                // it takes. Capped to the column width; a blank one falls back
                // to the session name at render time.
                'title' => $title,
                'notes' => $notes,
                'module_id' => $moduleId ? (int) $moduleId : null,
                'activity_type' => $activityType,
                'priority' => $authoritativePriority,
                'estimated_minutes' => $estimatedMinutes,
                'is_pinned' => $isPinned,
                'pinned_by' => $pinnedBy,
                'pinned_at' => $pinnedAt,
                'status' => 'pending',
            ];
        }

        // Capacity constraint validation
        if ($totalMinutes > $capacity) {
            $errors[] = "Total planned minutes ({$totalMinutes}) exceeds student capacity ({$capacity}).";
        }

        return [
            'valid' => empty($errors),
            'items' => $validatedItems,
            'total_minutes' => $totalMinutes,
            'errors' => $errors,
        ];
    }
}
