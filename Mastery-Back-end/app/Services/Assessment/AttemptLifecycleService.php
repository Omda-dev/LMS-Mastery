<?php

namespace App\Services\Assessment;

use App\Enums\AssessmentStatus;
use App\Enums\AttemptState;
use App\Events\AttemptSubmitted;
use App\Models\Assessment;
use App\Models\AssessmentForm;
use App\Models\AssessmentGroupForm;
use App\Models\Attempt;
use App\Models\Group;
use App\Models\Student;
use App\Services\CodeExecution\CodeQuestionConfig;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class AttemptLifecycleService
{
    /** @return array{0: Attempt, 1: bool} */
    public function startOrResume(Assessment $assessment, Student $student): array
    {
        return DB::transaction(function () use ($assessment, $student): array {
            $assessment = Assessment::query()->lockForUpdate()->findOrFail($assessment->id);

            $active = $assessment->attempts()
                ->where('student_id', $student->id)
                ->where('state', AttemptState::IN_PROGRESS->value)
                ->latest('started_at')
                ->first();

            if ($active) {
                // Assigned Groups (G-1): eligibility controls DISCOVERY and
                // NEW attempt starts only. A legitimate in-progress attempt
                // the student already owns stays resumable on its own
                // expires_at/submit lifecycle even if the student's group
                // membership (or the assessment's assigned groups) changed
                // after it started — only ownership + normal expiry apply.
                $this->expireIfNeeded($active);
                $active->refresh();

                if ($active->isInProgress()) {
                    return [$this->loadAttempt($active), true];
                }
            }

            // Phase O-1: a genuinely NEW attempt requires the CURRENT
            // availability window. Checked first among the new-attempt gates
            // (same generic message as every other rejection below, so the
            // response never reveals which specific rule stopped the start).
            // Pure temporal check — Assessment::isBeforeAvailabilityWindow()/
            // isPastLastAllowedStart() never consider publish status, group
            // eligibility, or attempt limits.
            if ($assessment->isBeforeAvailabilityWindow() || $assessment->isPastLastAllowedStart()) {
                throw new RuntimeException('This assessment is not available.');
            }

            if ($assessment->status !== AssessmentStatus::PUBLISHED) {
                throw new RuntimeException('This assessment is not available.');
            }

            // A genuinely NEW attempt requires CURRENT group eligibility.
            // Zero assigned groups keeps the historical "open to everyone"
            // default; one or more assigned groups requires an active
            // enrollment in at least one of them (Assessment::isVisibleToStudent()).
            if (! $assessment->isVisibleToStudent($student)) {
                throw new RuntimeException('This assessment is not available.');
            }

            $startedCount = $assessment->attempts()
                ->where('student_id', $student->id)
                ->count();
            $attemptLimit = max(1, (int) ($assessment->attempt_limit ?? $assessment->max_attempts ?? 1));

            if ($startedCount >= $attemptLimit) {
                throw new RuntimeException('The configured attempt limit has been reached.');
            }

            $form = $this->selectForm($assessment, $student);
            $snapshot = $this->snapshotItems(
                $form->loadMissing(['formQuestions.question', 'items.questionVersion']),
                $assessment,
                $student,
            );

            if ($snapshot === []) {
                throw new RuntimeException('No assessment form is available yet.');
            }

            $startedAt = now();
            $attempt = Attempt::query()->create([
                'assessment_id' => $assessment->id,
                'form_id' => $form->id,
                'assessment_form_id' => $form->id,
                'form_version' => $form->version,
                'student_id' => $student->id,
                'attempt_number' => $startedCount + 1,
                'state' => AttemptState::IN_PROGRESS,
                'started_at' => $startedAt,
                'expires_at' => $assessment->duration_minutes
                    ? $startedAt->copy()->addMinutes((int) $assessment->duration_minutes)
                    : null,
                'last_saved_at' => $startedAt,
                'item_order_snapshot' => $snapshot,
            ]);

            return [$this->loadAttempt($attempt), false];
        });
    }

    /**
     * Phase T-1: the concurrency-safe entry point for the scheduled sweep
     * (or any other caller acting on an attempt id rather than an
     * already-loaded, already-locked model). Wraps the existing, UNCHANGED
     * expireIfNeeded() in the same lock-then-re-check pattern submit()/
     * startOrResume() already use elsewhere in this class, so an overlapping
     * sweep run and a concurrent student request (submit/answer/show, all of
     * which either lock the row themselves or call expireIfNeeded() on a
     * freshly-refreshed model) can never both finalize the same attempt —
     * whichever transaction acquires the row lock first wins; the other's
     * expireIfNeeded() guard clause (`! $attempt->isInProgress()`) is then a
     * no-op once it re-reads the already-updated row. Returns false (not an
     * error) when the attempt no longer exists, is no longer in progress, or
     * has not actually reached its deadline by the time the lock lands.
     */
    public function expireAttemptIfDue(string $attemptId): bool
    {
        return DB::transaction(function () use ($attemptId): bool {
            $attempt = Attempt::query()->lockForUpdate()->find($attemptId);

            if (! $attempt) {
                return false;
            }

            return $this->expireIfNeeded($attempt);
        });
    }

    public function expireIfNeeded(Attempt $attempt): bool
    {
        $attempt->refresh();

        if (! $attempt->isInProgress() || ! $attempt->expires_at || $attempt->expires_at->isFuture()) {
            return false;
        }

        $attempt->update([
            'state' => AttemptState::AUTO_SUBMITTED,
            'submitted_at' => $attempt->expires_at,
            'auto_submitted_at' => now(),
            'last_saved_at' => now(),
        ]);
        $this->applyResultSelection($attempt->assessment, $attempt->student_id);
        AttemptSubmitted::dispatch($attempt->fresh());

        return true;
    }

    public function submit(Attempt $attempt): Attempt
    {
        return DB::transaction(function () use ($attempt): Attempt {
            $attempt = Attempt::query()->lockForUpdate()->findOrFail($attempt->id);

            if ($this->expireIfNeeded($attempt)) {
                return $this->loadAttempt($attempt->fresh());
            }

            if (! $attempt->isInProgress()) {
                throw new RuntimeException('Attempt has already been submitted.');
            }

            $attempt->update([
                'state' => AttemptState::SUBMITTED,
                'submitted_at' => now(),
                'last_saved_at' => now(),
            ]);
            $this->applyResultSelection($attempt->assessment, $attempt->student_id);
            AttemptSubmitted::dispatch($attempt->fresh());

            return $this->loadAttempt($attempt->fresh());
        });
    }

    public function remainingSeconds(Attempt $attempt): ?int
    {
        if (! $attempt->expires_at) {
            return null;
        }

        return max(0, now()->diffInSeconds($attempt->expires_at, false));
    }

    public function applyResultSelection(Assessment $assessment, string $studentId): void
    {
        $attempts = $assessment->attempts()
            ->where('student_id', $studentId)
            ->whereIn('state', [
                AttemptState::SUBMITTED->value,
                AttemptState::AUTO_SUBMITTED->value,
                AttemptState::GRADED->value,
            ])
            ->orderBy('attempt_number')
            ->get();

        if ($attempts->isEmpty()) {
            return;
        }

        $selected = match ($assessment->result_selection_rule) {
            'first' => $attempts->first(),
            'latest' => $attempts->last(),
            default => $attempts
                ->sortByDesc(fn (Attempt $candidate): array => [
                    (float) ($candidate->score ?? -1),
                    $candidate->attempt_number,
                ])
                ->first(),
        };

        $assessment->attempts()
            ->where('student_id', $studentId)
            ->update(['selected_for_result' => false]);

        // AI-assisted grading integration fix: this method is now called
        // more than once per attempt over its lifetime (once at submit, and
        // again whenever a later grading decision finalizes it — see
        // App\Actions\Grading\FinalizeAttemptGrading). On a later call, the
        // in-memory $selected model's `selected_for_result` can already
        // equal `true` from the DB read just above (a prior call already
        // set it) — Eloquent's dirty-tracking then sees the requested value
        // as unchanged from $selected's own `original` and silently skips
        // issuing the UPDATE, so it would never re-apply after the bulk
        // "set everyone false" just ran. A plain query-builder update always
        // issues the statement regardless of what $selected's in-memory
        // state happens to be.
        Attempt::query()->whereKey($selected->getKey())->update(['selected_for_result' => true]);
    }

    /**
     * Group-specific exam versions redesign: a form is now resolved by the
     * student's OWN assigned group (via assessment_group_forms), never by a
     * round-robin on the student's own attempt count. Zero assigned groups
     * preserves the historical open-assessment behavior — the single
     * default form, deterministically the first ready one (never round-robin
     * any more, even across multiple attempts — see the redesign's explicit
     * product decision).
     */
    private function selectForm(Assessment $assessment, Student $student): AssessmentForm
    {
        $assignedGroup = $this->resolveAssignedGroupForStudent($assessment, $student);

        $formsQuery = $assessment->forms()->with(['formQuestions', 'items.questionVersion']);
        $latestScopeId = $assessment->forms()
            ->whereNotNull('delivery_scope_id')
            ->where(fn ($query) => $query->whereHas('formQuestions')->orWhereHas('items'))
            ->latest('created_at')
            ->value('delivery_scope_id');

        if ($latestScopeId) {
            $formsQuery->where('delivery_scope_id', $latestScopeId);
        }

        $forms = $formsQuery
            ->orderByRaw('form_index is null')
            ->orderBy('form_index')
            ->orderBy('version')
            ->get()
            ->filter(fn (AssessmentForm $form): bool => $form->isDeliverable())
            ->values();

        if ($forms->isEmpty()) {
            throw new RuntimeException('No assessment form is available yet.');
        }

        if (! $assignedGroup) {
            return $forms->first();
        }

        $mapping = AssessmentGroupForm::query()
            ->where('assessment_id', $assessment->id)
            ->where('group_id', $assignedGroup->id)
            ->first();

        if (! $mapping) {
            throw new RuntimeException('No exam form has been assigned to your group yet. Contact an administrator.');
        }

        $form = $forms->firstWhere('id', $mapping->assessment_form_id);
        if (! $form) {
            throw new RuntimeException('No assessment form is available yet.');
        }

        return $form;
    }

    /**
     * The student's own assigned group among THIS assessment's assigned
     * groups only (never any other group the student might belong to
     * elsewhere). Null for a zero-assigned-group assessment. Never
     * arbitrarily resolves an ambiguous case — a student in more than one
     * of the assessment's own assigned groups fails loudly instead (the
     * redesign's explicit "do not use database order to resolve ambiguity"
     * rule); a student in none of them is a defensive guard only —
     * Assessment::isVisibleToStudent() already blocks that case earlier in
     * startOrResume().
     */
    private function resolveAssignedGroupForStudent(Assessment $assessment, Student $student): ?Group
    {
        $assignedGroupIds = $assessment->groups()->pluck('groups.id');
        if ($assignedGroupIds->isEmpty()) {
            return null;
        }

        $studentGroups = Group::query()
            ->whereIn('id', $assignedGroupIds)
            ->whereHas('students', fn ($query) => $query->where('students.id', $student->id)->where('enrollments.status', 'active'))
            ->get();

        if ($studentGroups->isEmpty()) {
            throw new RuntimeException('This assessment is not available.');
        }

        if ($studentGroups->count() > 1) {
            throw new RuntimeException('This assessment is misconfigured: you belong to more than one of its assigned groups, so no single form can be resolved. Contact an administrator.');
        }

        return $studentGroups->first();
    }

    /**
     * Builds this attempt's frozen delivery snapshot. The form's own
     * canonical/base order (assessment_form_questions.position/option_order)
     * is NEVER mutated here — only a per-attempt COPY is reordered, once, at
     * snapshot-build time, then frozen into attempts.item_order_snapshot for
     * the rest of the attempt's life (stable across refresh/resume/relogin —
     * this method never runs again for an existing attempt).
     */
    private function snapshotItems(AssessmentForm $form, Assessment $assessment, Student $student): array
    {
        $items = $form->formQuestions->isNotEmpty()
            ? $this->snapshotFromFormQuestions($form)
            : $this->snapshotFromLegacyItems($form);

        if ($assessment->randomize_item_order) {
            $items = $this->shuffleItemOrder($items, $assessment, $form, $student);
        }

        // Relabel `position` to match the (possibly shuffled) delivery
        // order — a per-attempt-snapshot-only relabeling of the COPY; the
        // form's own assessment_form_questions.position is untouched.
        $items = array_values($items);
        foreach ($items as $index => &$item) {
            $item['position'] = $index + 1;
        }
        unset($item);

        if ($assessment->randomize_option_order) {
            $items = array_map(
                fn (array $item) => $this->shuffleOptionOrder($item, $assessment, $form, $student),
                $items,
            );
        }

        return $items;
    }

    private function snapshotFromFormQuestions(AssessmentForm $form): array
    {
        return $form->formQuestions
            ->sortBy('position')
            ->values()
            ->map(function ($item): array {
                $safe = $this->studentSafeQuestion($item->question_snapshot ?? [], $item);
                $content = $safe['content'] ?? $safe['prompt'] ?? $safe['text'] ?? null;

                return [
                    'id' => $item->id,
                    'assessment_form_question_id' => $item->id,
                    'question_id' => $item->question_id,
                    'position' => $item->position,
                    'points' => $item->points,
                    // The form's own (now always-canonical, never
                    // assembly-time-randomized) option order — only a
                    // starting point; shuffleOptionOrder() below overwrites
                    // it per-attempt when randomize_option_order is on.
                    'option_order' => $item->option_order,
                    'topic_id' => $item->question?->topic_id ?? ($safe['topic_id'] ?? null),
                    ...$safe,
                    'content' => $content,
                    'prompt' => $content,
                ];
            })
            ->all();
    }

    private function snapshotFromLegacyItems(AssessmentForm $form): array
    {
        return $form->items
            ->sortBy('position')
            ->values()
            ->map(function ($item): array {
                $content = $item->questionVersion?->configuration['prompt'] ?? null;

                return [
                    'id' => $item->id,
                    'form_item_id' => $item->id,
                    'question_version_id' => $item->question_version_id,
                    'position' => $item->position,
                    'option_order' => $item->option_order,
                    'question_id' => $item->questionVersion?->question_id,
                    'type' => $item->questionVersion?->type?->value ?? $item->questionVersion?->type,
                    'content' => $content,
                    'prompt' => $content,
                    'options' => $item->questionVersion?->configuration['options'] ?? [],
                ];
            })
            ->all();
    }

    /**
     * Permutes the item LIST (never adds/removes/duplicates an item — same
     * question set, only order) using a deterministic hash keyed on stable
     * identifiers (assessment + form + student + each item's own id) — so a
     * hypothetical rebuild from the same inputs would reproduce identically,
     * even though nothing ever actually re-derives a stored snapshot.
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private function shuffleItemOrder(array $items, Assessment $assessment, AssessmentForm $form, Student $student): array
    {
        $seed = $assessment->id.'|'.$form->id.'|'.$student->id.'|item-order';

        return collect($items)
            ->sortBy(fn (array $item) => $this->hash($seed, (string) ($item['id'] ?? $item['question_id'] ?? '')))
            ->values()
            ->all();
    }

    /**
     * `options` is always a plain 0-indexed list by the time it reaches a
     * snapshot (Question::optionValues()/DeterministicAssemblyService already
     * strip the original associative option keys down to array_values()) —
     * `option_order` is therefore a permutation of NUMERIC INDICES into that
     * list, exactly matching the existing applyOptionOrder() frontend
     * contract (mastery-front-end/src/domain/assessment.js) and
     * DeterministicAssemblyService's own (now assembly-time-unused, but
     * still the same convention) option_order computation. A true/false
     * question (or anything with 0/1 options) is left untouched — nothing
     * meaningful to shuffle. Never touches `options`, `answer_key`,
     * `correct_answer`, `question_id`, or `points` — correctness is keyed,
     * not position-based (see GradingService), so shuffling display order
     * here can never change what counts as correct.
     */
    private function shuffleOptionOrder(array $item, Assessment $assessment, AssessmentForm $form, Student $student): array
    {
        $options = $item['options'] ?? [];
        if (! is_array($options) || count($options) < 2) {
            return $item;
        }

        $seed = $assessment->id.'|'.$form->id.'|'.$student->id.'|option-order|'.($item['id'] ?? $item['question_id'] ?? '');

        $item['option_order'] = collect(array_keys($options))
            ->sortBy(fn ($index) => $this->hash($seed, (string) $index))
            ->values()
            ->all();

        return $item;
    }

    /** Same tiny deterministic-hash pattern DeterministicAssemblyService::hash() already uses for its own seeded shuffles. */
    private function hash(string $seed, string $value): int
    {
        return (int) sprintf('%u', crc32($seed.'|'.$value));
    }

    /**
     * @param  mixed  $item  the AssessmentFormQuestion (with its live `question`
     *   relation loaded — see snapshotItems()'s `formQuestions.question`
     *   eager load), or null for the legacy FormItem/QuestionVersion path.
     */
    private function studentSafeQuestion(array $snapshot, mixed $item = null): array
    {
        unset($snapshot['answer_key'], $snapshot['rubric'], $snapshot['explanation']);

        if (($snapshot['type'] ?? null) === 'code') {
            $snapshot = array_merge($snapshot, $this->studentSafeCodeFields($snapshot, $item));
        }

        return $snapshot;
    }

    /**
     * Code V2 student delivery. `starter_code`/`language`/visible test cases
     * are NEVER part of the frozen question_snapshot (DeterministicAssemblyService
     * only ever writes content/type/status/topic_id/difficulty/marks/options/
     * answer_key/explanation — confirmed by reading it directly; untouched by
     * this change) — so this reads them from the LIVE Question instead,
     * gated by the exact same version_at staleness check GradingService uses
     * for numeric tolerance / code grading. Never rubric, never
     * reference_solution, never a hidden test — see CodeQuestionConfig::studentSafe().
     *
     * If the question was edited since this form was assembled, the safe
     * choice is to show NO starter code / no visible tests at all (rather
     * than a possibly-inconsistent live value) — the student can still
     * answer with a plain code submission, and grading independently
     * re-checks the same version_at guard and will route to REVIEW_REQUIRED
     * rather than silently grading against a config the student never saw.
     */
    private function studentSafeCodeFields(array $snapshot, mixed $item): array
    {
        $liveQuestion = $item?->question ?? null;
        if (! $liveQuestion) {
            return ['language' => null, 'starter_code' => '', 'visible_tests' => []];
        }

        $versionAt = $snapshot['version_at'] ?? null;
        $matchesDelivered = $versionAt === null || $versionAt === $liveQuestion->updated_at?->toISOString();

        if (! $matchesDelivered) {
            return ['language' => null, 'starter_code' => '', 'visible_tests' => []];
        }

        return CodeQuestionConfig::fromCorrectAnswer($liveQuestion->correct_answer)->studentSafe();
    }

    private function loadAttempt(Attempt $attempt): Attempt
    {
        return $attempt->load([
            'assessment',
            'form.items.questionVersion.question',
            'form.formQuestions',
            'answers',
        ]);
    }
}
