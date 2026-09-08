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
    public function index(): JsonResponse
    {
        Gate::authorize('viewAny', Assessment::class);

        return $this->success([
            'items' => AssessmentManagementResource::collection(
                Assessment::query()->with(['creator', 'groups'])->latest()->get()
            ),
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
        $createdByAcademic = $request->user()->hasRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value);
        $assessment = Assessment::create([
            ...$validated,
            'created_by' => $request->user()->id,
            'is_graded' => $type->isGraded(),
            // Academic-owned work is created by the required approver itself.
            'status' => $createdByAcademic ? AssessmentStatus::APPROVED : AssessmentStatus::DRAFT,
            'reviewed_by' => $createdByAcademic ? $request->user()->id : null,
            'reviewed_at' => $createdByAcademic ? now() : null,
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
        abort_unless(in_array($assessment->status, [AssessmentStatus::DRAFT, AssessmentStatus::REJECTED], true), 422, 'Only Draft or Rejected assessments can be edited.');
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

    public function publish(Assessment $assessment, BlueprintInspector $inspector): JsonResponse
    {
        Gate::authorize('publish', $assessment);
        abort_unless($assessment->status === AssessmentStatus::APPROVED, 422, 'Academic approval is required before publishing.');
        $assessment->load('blueprint.rows', 'blueprint.typeCounts', 'forms.formQuestions', 'forms.items');

        if ($assessment->isGraded() && ($reasons = $inspector->reasons($assessment)) !== []) {
            return $this->error('A complete blueprint is required before publishing.', 422, [
                'blueprint' => $reasons,
            ]);
        }
        $readyForms = $assessment->forms
            ->filter(fn ($form) => $form->isDeliverable())
            ->groupBy('delivery_scope_id')
            ->max(fn ($forms) => $forms->count()) ?? 0;
        if ($assessment->isGraded() && $readyForms < $assessment->form_count) {
            return $this->error('Generate all configured equivalent forms before publishing.', 422, [
                'forms' => ['required' => $assessment->form_count, 'ready' => $readyForms],
            ]);
        }

        $assessment->update(['status' => 'published']);

        return $this->success(
            AssessmentManagementResource::make($assessment->fresh()->load('creator')),
            'Assessment published successfully'
        );
    }

    public function submitForReview(Request $request, Assessment $assessment): JsonResponse
    {
        Gate::authorize('update', $assessment);
        abort_unless(in_array($assessment->status, [AssessmentStatus::DRAFT, AssessmentStatus::REJECTED], true), 422, 'Only Draft or Rejected assessments can be submitted for review.');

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
