<?php

namespace App\Http\Controllers\Api;

use App\Enums\AssessmentType;
use App\Enums\AssessmentStatus;
use App\Enums\RoleEnum;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Assessment\StoreAssessmentRequest;
use App\Http\Resources\AssessmentManagementResource;
use App\Models\Assessment;
use App\Services\Assessment\BlueprintInspector;
use App\Services\Notifications\InAppNotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class AssessmentManagementController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Assessment::class);

        // Incremental-load fix (Assessment Builder): this used to ->get()
        // the requester's ENTIRE assessment set in one response — fine while
        // the list was small, but the Assessments panel had no way to show
        // more than a page's worth without either loading everything up
        // front or growing the page indefinitely. Paginated the same way
        // QuestionReviewController::index() already does (same per_page
        // default/cap, same meta shape), so the frontend can fetch one page
        // at a time and append as the user scrolls.
        $perPage = max(1, min((int) $request->integer('per_page', 20), 100));

        $assessments = Assessment::query()
            ->with(['creator', 'groups'])
            ->when(
                $request->user()->hasRole(RoleEnum::INSTRUCTOR->value),
                fn ($query) => $query->where('created_by', $request->user()->id),
            )
            ->latest()
            ->paginate($perPage);

        return $this->success([
            'items' => AssessmentManagementResource::collection($assessments)->resolve(),
            'meta' => [
                'current_page' => $assessments->currentPage(),
                'last_page' => $assessments->lastPage(),
                'per_page' => $assessments->perPage(),
                'total' => $assessments->total(),
            ],
            'types' => collect(AssessmentType::cases())->map(fn ($type) => [
                'value' => $type->value,
                'graded' => $type->isGraded(),
            ]),
        ], 'Assessments retrieved successfully');
    }

    public function store(StoreAssessmentRequest $request): JsonResponse
    {
        Gate::authorize('create', Assessment::class);
        $validated = $request->validated();
        $groupIds = $validated['group_ids'] ?? null;
        unset($validated['group_ids']);

        $type = AssessmentType::from($validated['type']);
        $assessment = Assessment::create([
            // One-attempt-per-student redesign: attempt_limit/result_selection_rule
            // are no longer required from the frontend (StoreAssessmentRequest
            // now validates them as 'sometimes') — set explicitly here so the
            // in-memory model (and this response) reflects the same safe
            // defaults the `assessments` table's own columns already default
            // to, rather than leaving the attribute null until the next
            // fetch (Eloquent does not backfill a DB column default into the
            // model that just created the row).
            'attempt_limit' => 1,
            'result_selection_rule' => 'highest',
            ...$validated,
            'created_by' => $request->user()->id,
            'is_graded' => $type->isGraded(),
            // Everyone starts in draft. An instructor then submits for review;
            // the academic (who is the approver) publishes their own draft directly.
            'status' => AssessmentStatus::DRAFT,
        ]);

        if (is_array($groupIds)) {
            $assessment->groups()->sync($groupIds);
        }

        return $this->success(
            AssessmentManagementResource::make($assessment->load(['creator', 'groups'])),
            'Assessment created successfully',
            201
        );
    }

    public function update(StoreAssessmentRequest $request, Assessment $assessment): JsonResponse
    {
        Gate::authorize('update', $assessment);
        $editableStatuses = [AssessmentStatus::DRAFT, AssessmentStatus::REJECTED];
        // The academic is the approver — they may fix an assessment while it is
        // under their review instead of bouncing it back to the instructor.
        if ($request->user()->hasRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value)) {
            $editableStatuses[] = AssessmentStatus::IN_REVIEW;
        }
        abort_unless(in_array($assessment->status, $editableStatuses, true), 422, 'This assessment can no longer be edited.');
        $validated = $request->validated();
        $hasGroupIds = array_key_exists('group_ids', $validated);
        $groupIds = $validated['group_ids'] ?? [];
        unset($validated['group_ids']);

        $type = AssessmentType::from($validated['type']);
        $assessment->update([...$validated, 'is_graded' => $type->isGraded()]);

        if ($hasGroupIds && is_array($groupIds)) {
            $assessment->groups()->sync($groupIds);
        }

        return $this->success(
            AssessmentManagementResource::make($assessment->fresh()->load(['creator', 'groups'])),
            'Assessment updated successfully'
        );
    }

    public function publish(Request $request, Assessment $assessment, BlueprintInspector $inspector): JsonResponse
    {
        Gate::authorize('publish', $assessment);
        // Only the academic can reach here (policy). They may publish their own
        // draft/rejected work directly, or an instructor's already-approved work.
        abort_unless(
            in_array($assessment->status, [
                AssessmentStatus::DRAFT,
                AssessmentStatus::REJECTED,
                AssessmentStatus::APPROVED,
            ], true),
            422,
            'This assessment cannot be published in its current state.',
        );
        $assessment->load('blueprint.rows', 'blueprint.typeCounts', 'forms.formQuestions', 'forms.items', 'groups', 'groupForms');

        if ($assessment->isGraded() && ($reasons = $inspector->reasons($assessment)) !== []) {
            return $this->error('A complete blueprint is required before publishing.', 422, [
                'blueprint' => $reasons,
            ]);
        }

        $assignedGroupCount = $assessment->groups->count();
        // Group-specific exam versions redesign: with assigned groups, the
        // AUTHORITATIVE required form count is the group count itself
        // (AssessmentAssemblyController::assemble() already assembles
        // exactly that many) — never the possibly-stale `assessments.
        // form_count` column, which is no longer kept in sync with group
        // count on every group change.
        $requiredFormCount = $assignedGroupCount > 0 ? $assignedGroupCount : $assessment->form_count;

        $deliverableByScope = $assessment->forms
            ->filter(fn ($form) => $form->isDeliverable())
            ->groupBy('delivery_scope_id');
        // The scope with the most ready forms is "the current assembly" —
        // the same one $readyForms below measures. Scoping the group-mapping
        // check to only these forms (rather than every form this assessment
        // has EVER had) avoids flagging a stale, orphaned form left over
        // from an earlier assembly run with a different (larger) form count
        // as "unmapped" — DeterministicAssemblyService's own reassembly
        // cleanup only ever deletes forms within the newly-requested seed
        // range, a pre-existing behavior this redesign does not change.
        $currentScopeForms = $deliverableByScope->sortByDesc(fn ($forms) => $forms->count())->first() ?? collect();
        $readyForms = $currentScopeForms->count();
        if ($assessment->isGraded() && $readyForms < $requiredFormCount) {
            return $this->error('Generate all configured equivalent forms before publishing.', 422, [
                'forms' => ['required' => $requiredFormCount, 'ready' => $readyForms],
            ]);
        }

        // Group -> Form assignment completeness (redesign requirement 7):
        // every assigned group must have exactly one mapped form, and every
        // form produced by the latest assembly must be mapped to exactly
        // one assigned group — never silently fall back to another form.
        if ($assessment->isGraded() && $assignedGroupCount > 0) {
            $mappingError = $this->groupFormMappingError($assessment, $currentScopeForms);
            if ($mappingError !== null) {
                return $this->error($mappingError['message'], 422, $mappingError['details']);
            }
        }

        $assessment->update([
            'status' => 'published',
            'reviewed_by' => $assessment->reviewed_by ?? $request->user()->id,
            'reviewed_at' => $assessment->reviewed_at ?? now(),
        ]);

        // Notifications integration: only reached on a genuine transition
        // into `published` — the abort_unless guard above already prevents
        // this method from running again while status stays `published`
        // (calling publish() a second time in a row 422s before this line),
        // so a repeated publish attempt can never spam a duplicate here.
        $this->notifyStudentsOfPublish($assessment);

        return $this->success(
            AssessmentManagementResource::make($assessment->fresh()->load('creator')),
            'Assessment published successfully'
        );
    }

    /**
     * @param  \Illuminate\Support\Collection  $currentScopeForms  the same deliverable-forms-in-the-current-scope collection publish() already computed
     * @return array{message: string, details: array}|null  null when the mapping is already complete
     */
    private function groupFormMappingError(Assessment $assessment, $currentScopeForms): ?array
    {
        $assignedGroups = $assessment->groups;
        $mappings = $assessment->groupForms;

        $assignedGroupIds = $assignedGroups->pluck('id')->map(fn ($id) => (string) $id)->values();
        $mappedGroupIds = $mappings->pluck('group_id')->map(fn ($id) => (string) $id)->values();

        $unmappedGroupIds = $assignedGroupIds->diff($mappedGroupIds);
        if ($unmappedGroupIds->isNotEmpty()) {
            $unmappedNames = $assignedGroups
                ->filter(fn ($group) => $unmappedGroupIds->contains((string) $group->id))
                ->pluck('name')->values()->all();

            return [
                'message' => 'Every assigned group must have exactly one assigned form before publishing.',
                'details' => ['reason' => 'unmapped_groups', 'groups' => $unmappedNames],
            ];
        }

        $deliverableFormIds = $currentScopeForms->pluck('id')->map(fn ($id) => (string) $id)->values();
        $mappedFormIds = $mappings->pluck('assessment_form_id')->map(fn ($id) => (string) $id)->values();
        $unmappedFormIds = $deliverableFormIds->diff($mappedFormIds);

        if ($unmappedFormIds->isNotEmpty()) {
            return [
                'message' => 'Every assembled form must be assigned to a group before publishing.',
                'details' => ['reason' => 'unmapped_forms', 'form_count' => $unmappedFormIds->count()],
            ];
        }

        return null;
    }

    /**
     * Recipient resolution deliberately mirrors Assessment::
     * scopeVisibleToStudent() (G-1) instead of inventing a new eligibility
     * concept: assigned Groups' active members only, or — when zero groups
     * are assigned, exactly matching that scope's own "doesntHave('groups')"
     * default — the same Student-role population sendToRoles() already uses
     * for every other role-wide notification in this controller
     * (submitForReview() above).
     */
    private function notifyStudentsOfPublish(Assessment $assessment): void
    {
        $service = app(InAppNotificationService::class);
        $title = "New assessment assigned: {$assessment->title}";
        $message = 'A new assessment has been assigned to you.';
        if ($assessment->available_from) {
            $message .= ' Available from '.$assessment->available_from->format('M j, Y g:i A').'.';
        }
        if ($assessment->due_at) {
            $message .= ' Due '.$assessment->due_at->format('M j, Y g:i A').'.';
        }
        $params = ['assessmentId' => $assessment->id];

        $assessment->loadMissing('groups');
        if ($assessment->groups->isNotEmpty()) {
            // Merge every assigned group's active members into ONE collection
            // before a single sendToUsers() call, so a student who belongs to
            // more than one assigned group is only ever notified once —
            // sendToUsers() already dedupes by user id (the same pattern
            // AcademicSmartGroupController::sendMembershipNotifications() uses).
            $recipients = $assessment->groups
                ->flatMap(fn ($group) => $group->students()->wherePivot('status', 'active')->get())
                ->map(fn ($student) => $student->user)
                ->filter();

            $service->sendToUsers($recipients, 'announcement', $title, $message, 'assessments', $params);

            return;
        }

        // Zero assigned groups: current product semantics (the same
        // scopeVisibleToStudent() default) make this assessment visible to
        // every eligible student, not none — so notify that same population.
        $service->sendToRoles([RoleEnum::STUDENT->value], 'announcement', $title, $message, 'assessments', $params);
    }

    public function submitForReview(Request $request, Assessment $assessment, BlueprintInspector $inspector): JsonResponse
    {
        Gate::authorize('update', $assessment);
        abort_unless(in_array($assessment->status, [AssessmentStatus::DRAFT, AssessmentStatus::REJECTED], true), 422, 'Only Draft or Rejected assessments can be submitted for review.');

        // The academic reviews against a saved blueprint — don't let a graded
        // assessment reach them with nothing (or a half-filled blueprint) saved.
        if ($assessment->isGraded() && ($reasons = $inspector->reasons($assessment)) !== []) {
            return $this->error('Save a complete blueprint before submitting this assessment for review.', 422, [
                'blueprint' => $reasons,
            ]);
        }

        $assessment->update([
            'status' => AssessmentStatus::IN_REVIEW,
            'reviewed_by' => null,
            'reviewed_at' => null,
            'rejection_reason' => null,
        ]);
        app(InAppNotificationService::class)->sendToRoles(
            [RoleEnum::ACADEMIC_ADMINISTRATOR->value],
            'approval',
            'Assessment needs approval',
            "{$assessment->title} was submitted by {$request->user()->name}.",
            'assessment-builder',
            ['assessmentId' => $assessment->id],
            $request->user()->id,
        );

        return $this->success(AssessmentManagementResource::make($assessment->fresh()->load('creator')), 'Assessment submitted for Academic review');
    }

    public function review(Request $request, Assessment $assessment): JsonResponse
    {
        Gate::authorize('publish', $assessment);
        abort_unless($assessment->status === AssessmentStatus::IN_REVIEW, 422, 'Only assessments in review can be decided.');
        $validated = $request->validate(['decision' => ['required', 'in:approve,reject'], 'reason' => ['nullable', 'string', 'max:1000', 'required_if:decision,reject']]);
        $approved = $validated['decision'] === 'approve';
        $assessment->update([
            'status' => $approved ? AssessmentStatus::APPROVED : AssessmentStatus::REJECTED,
            'reviewed_by' => $request->user()->id,
            'reviewed_at' => now(),
            'rejection_reason' => $approved ? null : $validated['reason'],
        ]);
        app(InAppNotificationService::class)->send(
            $assessment->creator,
            'approval',
            $approved ? 'Assessment approved' : 'Assessment rejected',
            $approved ? "{$assessment->title} is approved and ready for publication." : "{$assessment->title} needs changes. Reason: {$validated['reason']}",
            'assessment-builder',
            ['assessmentId' => $assessment->id],
        );

        return $this->success(AssessmentManagementResource::make($assessment->fresh()->load('creator')), $approved ? 'Assessment approved' : 'Assessment rejected');
    }
}
