<?php

namespace App\Http\Controllers\Api;

use App\Enums\QuestionSource;
use App\Enums\QuestionStatus;
use App\Exceptions\BankGapException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Assessment\AssembleFormsRequest;
use App\Http\Requests\Api\Assessment\UpdateFormMarksRequest;
use App\Http\Requests\Api\Assessment\UpdateGroupFormsRequest;
use App\Http\Resources\AssessmentFormResource;
use App\Models\Assessment;
use App\Models\AssessmentForm;
use App\Models\AssessmentGroupForm;
use App\Services\Assessment\AssemblySeedResolver;
use App\Services\Assessment\DeterministicAssemblyService;
use App\Services\Security\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class AssessmentAssemblyController extends Controller
{
    public function index(Assessment $assessment): JsonResponse
    {
        Gate::authorize('viewAny', Assessment::class);
        $forms = $assessment->forms()
            ->with([
                'deliveryScope',
                'assessment',
                // Frozen snapshot drives the preview; the question relation only
                // supplies immutable display metadata (topic name, source).
                'formQuestions.question:id,topic_id,source,type',
                'formQuestions.question.topic:id,name',
                // Group-specific exam versions redesign: which assigned
                // group (if any) this form belongs to — read-only display,
                // never itself the source of truth for student form
                // resolution (AttemptLifecycleService reads
                // assessment_group_forms directly).
                'groupAssignment.group:id,name',
            ])
            // Manual marks-override feature: AssessmentFormResource's
            // locked_by_attempts reads this — loaded here (not lazily per
            // resource) so the whole listing stays free of N+1 queries.
            ->withCount('attempts')
            ->orderByDesc('created_at')
            ->get();

        return $this->success(['items' => AssessmentFormResource::collection($forms)], 'Forms retrieved successfully');
    }

    /**
     * GET /api/assessments/{assessment}/group-forms
     *
     * Current Group -> Form assignments plus every assigned group's mapping
     * status, so the frontend can render "clearly show unmapped groups"
     * without a second round trip.
     */
    public function groupForms(Assessment $assessment): JsonResponse
    {
        Gate::authorize('viewAny', Assessment::class);

        $groups = $assessment->groups()->get(['groups.id', 'groups.name']);
        $mappings = $assessment->groupForms()->with('form:id,form_index,version')->get();
        $mappingByGroupId = $mappings->keyBy(fn (AssessmentGroupForm $m) => (string) $m->group_id);

        return $this->success([
            'groups' => $groups->map(fn ($group) => [
                'group_id' => $group->id,
                'group_name' => $group->name,
                'assessment_form_id' => $mappingByGroupId->get((string) $group->id)?->assessment_form_id,
            ])->values(),
            'mappings' => $mappings->map(fn (AssessmentGroupForm $m) => [
                'group_id' => $m->group_id,
                'assessment_form_id' => $m->assessment_form_id,
            ])->values(),
        ], 'Group-form assignments retrieved successfully');
    }

    /**
     * PUT /api/assessments/{assessment}/group-forms — a full replace of this
     * assessment's Group -> Form assignments (see UpdateGroupFormsRequest
     * for the exact validation this relies on). Never touches Attempt rows
     * — an already-started attempt's own `form_id` was captured once, at
     * attempt-creation time, and is never re-derived from this mapping
     * afterward (AttemptLifecycleService::startOrResume() only reads it for
     * a brand-new attempt).
     */
    public function updateGroupForms(UpdateGroupFormsRequest $request, Assessment $assessment): JsonResponse
    {
        $mappings = collect($request->validated('mappings'));

        DB::transaction(function () use ($assessment, $mappings) {
            AssessmentGroupForm::query()->where('assessment_id', $assessment->id)->delete();

            foreach ($mappings as $mapping) {
                AssessmentGroupForm::query()->create([
                    'assessment_id' => $assessment->id,
                    'group_id' => $mapping['group_id'],
                    'assessment_form_id' => $mapping['assessment_form_id'],
                ]);
            }
        });

        return $this->groupForms($assessment);
    }

    public function assemble(
        AssembleFormsRequest $request,
        Assessment $assessment,
        DeterministicAssemblyService $service,
        AssemblySeedResolver $seedResolver
    ): JsonResponse {
        Gate::authorize('assemble', $assessment);

        // Group-specific exam versions: when an assessment has assigned
        // groups, exactly N forms are assembled (one per group, matching
        // the 1-to-1 requirement enforced by assessment_group_forms and
        // publish()). When zero groups are assigned, the assessment uses
        // the user-configured form count — either explicitly requested
        // in the request payload or persisted on the assessment model.
        $options = $request->validated();
        $groupCount = $assessment->groups()->count();
        $options['form_count'] = $groupCount > 0
            ? $groupCount
            : (int) ($options['form_count'] ?? $assessment->form_count ?? 1);

        // Phase S-1: seed is backend-owned. The normal Academic request omits
        // it entirely; the resolver reuses the persisted base seed for this
        // (assessment, delivery scope) if one already exists, or generates a
        // fresh one. An explicit seed (still accepted for backward
        // compatibility) always wins. DeterministicAssemblyService itself is
        // unchanged — it still just receives a plain positive int in
        // $options['seed'], exactly as before.
        $options['seed'] = $seedResolver->resolve(
            $assessment,
            $options['audience_key'],
            isset($options['seed']) ? (int) $options['seed'] : null,
        );

        try {
            $result = $service->assemble($assessment, $request->user(), $options);
        } catch (BankGapException $exception) {
            return response()->json([
                'success' => false,
                'message' => 'Approved Question Bank cannot satisfy the blueprint.',
                'code' => 'bank_gap',
                'details' => $exception->details,
            ], 409);
        }

        // Additive: give the enriched resource the immutable display metadata it
        // needs without changing the assembler's own eager-loads. `$result['forms']`
        // may be a base Collection, so load per model rather than on the collection.
        $result['forms']->each(fn ($form) => $form->loadMissing([
            'deliveryScope', 'assessment', 'formQuestions.question.topic', 'groupAssignment.group',
        ])->loadCount('attempts'));

        return $this->success([
            'forms' => AssessmentFormResource::collection($result['forms']),
            'checks' => $result['checks'],
            'created' => $result['created'],
            'repeatable' => $result['repeatable'],
        ], $result['created'] ? 'Equivalent forms assembled successfully' : 'Existing deterministic forms returned');
    }

    /**
     * Manual override of AI-allocated question marks (completed audit:
     * Form Assembly is the chosen editing surface). Scoped to exactly one
     * generated form — never the blueprint's own AI allocation arrays,
     * never another form, never the Question Bank's default mark. See the
     * class docblocks on UpdateFormMarksRequest and AssessmentFormResource
     * for the full split of responsibilities.
     */
    public function updateMarks(
        UpdateFormMarksRequest $request,
        Assessment $assessment,
        AssessmentForm $form,
        AuditService $audit,
    ): JsonResponse {
        Gate::authorize('update', $assessment);

        abort_unless((string) $form->assessment_id === (string) $assessment->id, 404);

        $form->loadMissing('formQuestions');
        $existingIds = $form->formQuestions->pluck('id')->map(fn ($id) => (string) $id)->sort()->values()->all();

        $items = collect($request->validated('items'));
        $submittedIds = $items->pluck('id')->map(fn ($id) => (string) $id)->sort()->values()->all();

        // Every question currently on this form must be included — a
        // partial submission would make the total-marks check below
        // meaningless (a "correct" sum of only some of the questions is not
        // actually correct), and a foreign id (already rejected per-item by
        // UpdateFormMarksRequest's scoped exists rule) would also surface
        // here as a set mismatch.
        if ($existingIds !== $submittedIds) {
            return $this->error(
                'The submitted marks must cover every question currently on this form, with no other form\'s question included.',
                422
            );
        }

        // REQUIRED safety guard (audit section J/K): once any attempt
        // — in progress or submitted — references this form, its marks are
        // immutable. GradingService::marks() reads AssessmentFormQuestion::
        // points LIVE at grading time, so mutating it after a student has
        // received the form could silently change that student's grading.
        if ($form->attempts()->exists()) {
            return $this->error(
                'This form already has student attempts and its marks can no longer be changed.',
                422
            );
        }

        $totalMarks = (float) ($assessment->blueprint?->total_marks ?? 0);
        // Cents-safe comparison throughout — never raw float equality (the
        // documented 14.99-vs-15.00 rounding risk).
        $proposedTotalCents = (int) round($items->sum(fn ($item) => (float) $item['points']) * 100);
        $requiredTotalCents = (int) round($totalMarks * 100);

        if ($proposedTotalCents !== $requiredTotalCents) {
            $proposedTotal = number_format($proposedTotalCents / 100, 2, '.', '');
            $requiredTotal = number_format($requiredTotalCents / 100, 2, '.', '');

            return $this->error(
                "The submitted marks sum to {$proposedTotal}, but this assessment's total marks is {$requiredTotal}. Adjust the values so they sum to exactly {$requiredTotal}.",
                422,
                ['proposed_total' => $proposedTotal, 'required_total' => $requiredTotal]
            );
        }

        DB::transaction(function () use ($items, $form, $request, $audit) {
            $formQuestionsById = $form->formQuestions->keyBy(fn ($fq) => (string) $fq->id);

            foreach ($items as $item) {
                $formQuestion = $formQuestionsById->get((string) $item['id']);
                $oldPoints = (float) $formQuestion->points;
                $newPoints = round((float) $item['points'], 2);

                // A no-op edit (value unchanged) writes nothing and leaves
                // no audit trail noise — only genuine changes are recorded.
                if (abs($oldPoints - $newPoints) < 0.001) {
                    continue;
                }

                // Never touches Question::default_points/mark, never touches
                // assessment_blueprints' allocation arrays, never touches
                // any OTHER AssessmentFormQuestion row — only this exact
                // form item, on this exact form.
                $snapshot = is_array($formQuestion->question_snapshot) ? $formQuestion->question_snapshot : [];
                $snapshot['marks'] = $newPoints;
                $formQuestion->update([
                    'points' => $newPoints,
                    'question_snapshot' => $snapshot,
                ]);

                // Optional, small audit trail (no new columns/migration) —
                // reuses the exact AuditService already used for exam
                // violations and answer tampering elsewhere in this app.
                $audit->record(
                    $request,
                    'form_marks_override',
                    'assessment.form.marks.updated',
                    'updated',
                    $request->user(),
                    [
                        'assessment_id' => $form->assessment_id,
                        'form_id' => $form->id,
                        'assessment_form_question_id' => $formQuestion->id,
                        'old_points' => $oldPoints,
                        'new_points' => $newPoints,
                    ]
                );
            }
        });

        $form->refresh()->load([
            'deliveryScope', 'assessment',
            'formQuestions.question:id,topic_id,source,type',
            'formQuestions.question.topic:id,name',
        ])->loadCount('attempts');

        return $this->success(AssessmentFormResource::make($form), 'Marks updated successfully');
    }

    public function readiness(): JsonResponse
    {
        Gate::authorize('viewAny', Assessment::class);

        // Backward compatible: `items` is byte-for-byte the same
        // APPROVED-only payload as before this addition. `pending_ai` is
        // purely additive, read-only visibility (Form Assembly
        // readiness/helper-text feature) — it must never be added to /
        // substituted for `approved_count`, and never influences which
        // questions DeterministicAssemblyService selects.
        return $this->success([
            'items' => $this->approvedReadiness(),
            'pending_ai' => $this->pendingAiReadiness(),
        ], 'Approved bank readiness retrieved successfully');
    }

    /**
     * Same (topic_id, difficulty, type) grouping the previous implementation
     * produced by fetching every APPROVED question and grouping in PHP —
     * now aggregated with GROUP BY/COUNT so only the (small) number of
     * grouped rows crosses the DB boundary instead of the entire approved
     * bank (performance investigation: bank/readiness confirmed bottleneck).
     * difficulty/type are read as raw column values via COALESCE/NULLIF
     * (bypassing the enum cast a model read would apply — 'unknown' is not
     * a valid enum case and would fail to hydrate), matching the previous
     * getRawOriginal(...) ?: 'unknown' fallback exactly.
     *
     * Canonical-identity migration: reads from `question_bank` (the
     * canonical Question table — see Question::$table) instead of the
     * legacy `questions`. question_bank.topic_id is TEXT (not a typed FK to
     * topics.id, which is uuid) — verified directly (a plain `=` join
     * throws "operator does not exist: uuid = text"), so the join casts
     * topics.id to text explicitly. All columns selected/filtered here
     * (topic_id, status, difficulty, type, source) already exist on
     * question_bank — verified directly, no schema change made.
     *
     * @return Collection<int, array{topic_id: ?string, topic_name: ?string, difficulty: string, question_type: string, approved_count: int}>
     */
    private function approvedReadiness(): Collection
    {
        return DB::table('question_bank')
            ->leftJoin('topics', DB::raw('topics.id::text'), '=', 'question_bank.topic_id')
            ->where('question_bank.status', QuestionStatus::APPROVED->value)
            ->selectRaw(
                'question_bank.topic_id as topic_id, topics.name as topic_name, '
                ."COALESCE(NULLIF(question_bank.difficulty, ''), 'unknown') as difficulty, "
                ."COALESCE(NULLIF(question_bank.type, ''), 'unknown') as question_type, "
                .'COUNT(*) as approved_count'
            )
            ->groupBy('question_bank.topic_id', 'topics.name')
            ->groupByRaw("COALESCE(NULLIF(question_bank.difficulty, ''), 'unknown'), COALESCE(NULLIF(question_bank.type, ''), 'unknown')")
            ->get()
            ->map(fn ($row) => [
                'topic_id' => $row->topic_id,
                'topic_name' => $row->topic_name,
                'difficulty' => $row->difficulty,
                'question_type' => $row->question_type,
                'approved_count' => (int) $row->approved_count,
            ])->values();
    }

    /**
     * Read-only visibility only: counts AI-generated questions that are
     * DRAFT (generated, not yet accepted by the generating
     * Instructor/Academic — see QuestionController::acceptGenerated()) or
     * IN_REVIEW (accepted, now awaiting governance via
     * QuestionReviewController::decide()), grouped by the exact same
     * (topic, difficulty, type) dimensions as the approved rows above so
     * the frontend can match a pending-AI cell to its corresponding
     * coverage gap. Deliberately excludes APPROVED (already counted
     * above), REJECTED, RETIRED and ARCHIVED — none of those are "on their
     * way" to filling a gap. Never affects assembly eligibility, which
     * remains exclusively APPROVED, unchanged, in DeterministicAssemblyService.
     *
     * Aggregated in SQL (COUNT(*) FILTER (WHERE ...), Postgres-specific
     * conditional aggregation) instead of fetching every pending-AI
     * question row and counting twice per group in PHP — same grouping,
     * same per-status counts, just computed by the database.
     *
     * Canonical-identity migration: reads from `question_bank` — same join
     * cast rationale as approvedReadiness() above (question_bank.topic_id
     * is TEXT, topics.id is uuid).
     *
     * @return Collection<int, array{topic_id: ?string, topic_name: ?string, difficulty: string, question_type: string, draft_count: int, in_review_count: int}>
     */
    private function pendingAiReadiness(): Collection
    {
        return DB::table('question_bank')
            ->leftJoin('topics', DB::raw('topics.id::text'), '=', 'question_bank.topic_id')
            ->whereIn('question_bank.source', [QuestionSource::AI->value, QuestionSource::AI_GENERATED->value])
            ->whereIn('question_bank.status', [QuestionStatus::DRAFT->value, QuestionStatus::IN_REVIEW->value])
            ->selectRaw(
                'question_bank.topic_id as topic_id, topics.name as topic_name, '
                ."COALESCE(NULLIF(question_bank.difficulty, ''), 'unknown') as difficulty, "
                ."COALESCE(NULLIF(question_bank.type, ''), 'unknown') as question_type, "
                .'COUNT(*) FILTER (WHERE question_bank.status = ?) as draft_count, '
                .'COUNT(*) FILTER (WHERE question_bank.status = ?) as in_review_count',
                [QuestionStatus::DRAFT->value, QuestionStatus::IN_REVIEW->value]
            )
            ->groupBy('question_bank.topic_id', 'topics.name')
            ->groupByRaw("COALESCE(NULLIF(question_bank.difficulty, ''), 'unknown'), COALESCE(NULLIF(question_bank.type, ''), 'unknown')")
            ->get()
            ->map(fn ($row) => [
                'topic_id' => $row->topic_id,
                'topic_name' => $row->topic_name,
                'difficulty' => $row->difficulty,
                'question_type' => $row->question_type,
                'draft_count' => (int) $row->draft_count,
                'in_review_count' => (int) $row->in_review_count,
            ])->values();
    }
}
