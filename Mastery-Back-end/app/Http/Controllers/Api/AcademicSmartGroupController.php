<?php

namespace App\Http\Controllers\Api;

use App\Actions\Groups\EvaluateSmartGroup;
use App\Enums\GroupStatus;
use App\Enums\GroupType;
use App\Enums\RoleEnum;
use App\Http\Controllers\Controller;
use App\Http\Resources\SmartGroupResource;
use App\Models\MasteryGroup;
use App\Services\Notifications\InAppNotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AcademicSmartGroupController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->authorizeAcademic($request);

        $groups = MasteryGroup::query()
            ->where('type', GroupType::SMART->value)
            ->with([
                'smartGroupRules',
                'smartGroupMemberships.student',
                'focusTopic',
                'creator',
            ])
            ->withCount('smartGroupMemberships')
            ->latest()
            ->get();

        return $this->success(
            [
                'items' => SmartGroupResource::collection($groups)->resolve(),
            ],
            'Smart groups retrieved successfully',
        );
    }

    public function review(
        Request $request,
        MasteryGroup $group,
        EvaluateSmartGroup $evaluator
    ): JsonResponse {
        $this->authorizeAcademic($request);
        $this->assertSmartGroup($group);

        $validated = $request->validate([
            'decision' => [
                'required',
                Rule::in(['approve', 'reject', 'archive']),
            ],
            'note' => [
                'nullable',
                'string',
                'max:1000',
            ],
        ]);

        $decision = $validated['decision'];
        $note = $validated['note'] ?? null;

        if ($decision === 'approve') {
            abort_unless(
                $this->groupStatus($group) === GroupStatus::PENDING_APPROVAL->value,
                409,
                'Only pending Smart Groups can be approved.',
            );

            $group->update([
                'status' => GroupStatus::ACTIVE,
                'approval_note' => $note,
                'reviewed_by' => $request->user()->id,
                'reviewed_at' => now(),
            ]);

            /*
             * Membership evaluation happens only after approval.
             */
            $evaluator->handle(
                $group->fresh(),
                'approval',
            );
        } elseif ($decision === 'reject') {
            abort_unless(
                $this->groupStatus($group) === GroupStatus::PENDING_APPROVAL->value,
                409,
                'Only pending Smart Groups can be rejected.',
            );

            $group->update([
                'status' => GroupStatus::REJECTED,
                'approval_note' => $note,
                'reviewed_by' => $request->user()->id,
                'reviewed_at' => now(),
            ]);
        } else {
            abort_unless(
                $this->groupStatus($group) === GroupStatus::ACTIVE->value,
                409,
                'Only active Smart Groups can be archived.',
            );

            $group->update([
                'status' => GroupStatus::ARCHIVED,
                'approval_note' => $note ?? $group->approval_note,
                'reviewed_by' => $request->user()->id,
                'reviewed_at' => now(),
            ]);
        }

        $group->loadMissing([
            'creator',
            'smartGroupMemberships.student.user',
        ]);

        $this->sendReviewNotification(
            $group,
            $decision,
            $note,
        );

        if ($decision === 'approve') {
            $this->sendMembershipNotifications($group);
        }

        return $this->success(
            $this->present(
                $group->fresh(),
            ),
            'Smart Group lifecycle updated successfully',
        );
    }

    public function update(
        Request $request,
        MasteryGroup $group
    ): JsonResponse {
        $this->authorizeAcademic($request);
        $this->assertPendingSmartGroup($group);

        $validated = $request->validate([
            'name' => [
                'sometimes',
                'required',
                'string',
                'max:255',
            ],
            'purpose' => [
                'sometimes',
                'nullable',
                'string',
                'max:1000',
            ],
            'topic_id' => [
                'sometimes',
                'nullable',
                'uuid',
                'exists:topics,id',
            ],
        ]);

        $group->fill([
            'name' => $validated['name'] ?? $group->name,

            'purpose' => array_key_exists('purpose', $validated)
                ? $validated['purpose']
                : $group->purpose,

            'focus_topic_id' => array_key_exists('topic_id', $validated)
                ? $validated['topic_id']
                : $group->focus_topic_id,
        ]);

        $group->save();

        return $this->success(
            $this->present($group->fresh()),
            'Smart Group updated',
        );
    }

    public function destroy(
        Request $request,
        MasteryGroup $group
    ): JsonResponse {
        $this->authorizeAcademic($request);
        $this->assertPendingSmartGroup($group);

        $group->delete();

        return $this->success(
            null,
            'Smart Group deleted',
        );
    }

    /**
     * Ensure the target resource is a Smart Group.
     */
    private function assertSmartGroup(MasteryGroup $group): void
    {
        abort_unless(
            $this->isSmartGroup($group),
            404,
        );
    }

    /**
     * Ensure the group is a Smart Group awaiting approval.
     */
    private function assertPendingSmartGroup(MasteryGroup $group): void
    {
        $this->assertSmartGroup($group);

        abort_unless(
            $this->groupStatus($group) === GroupStatus::PENDING_APPROVAL->value,
            422,
            'Only groups awaiting approval can be changed.',
        );
    }

    /**
     * Check whether the group is a Smart Group.
     */
    private function isSmartGroup(MasteryGroup $group): bool
    {
        return ($group->type?->value ?? $group->type) === GroupType::SMART->value;
    }

    /**
     * Return the normalized group status value.
     */
    private function groupStatus(MasteryGroup $group): ?string
    {
        return $group->status?->value ?? $group->status;
    }

    /**
     * Build the Smart Group API representation.
     */
    private function present(MasteryGroup $group): SmartGroupResource
    {
        return SmartGroupResource::make(
            $group
                ->load([
                    'smartGroupRules',
                    'smartGroupMemberships.student',
                    'focusTopic',
                    'creator',
                ])
                ->loadCount('smartGroupMemberships'),
        );
    }

    /**
     * Notify the Smart Group owner about the review decision.
     */
    private function sendReviewNotification(
        MasteryGroup $group,
        string $decision,
        ?string $note
    ): void {
        if (! $group->creator) {
            return;
        }

        $message = "{$group->name} was {$decision} by the Academic Administrator.";

        if ($note) {
            $message .= " Note: {$note}";
        }

        app(InAppNotificationService::class)->send(
            $group->creator,
            'approval',
            "Smart Group {$decision}",
            $message,
            'instructor-groups',
            [
                'groupId' => $group->id,
            ],
        );
    }

    /**
     * Notify students after a Smart Group becomes active.
     */
    private function sendMembershipNotifications(
        MasteryGroup $group
    ): void {
        app(InAppNotificationService::class)->sendToUsers(
            $group->smartGroupMemberships
                ->map(fn($membership) => $membership->student?->user)
                ->filter(),
            'announcement',
            'You joined a Smart Group',
            "{$group->name} is now active and available in your learning workspace.",
            'student-smart-groups',
            [
                'groupId' => $group->id,
            ],
        );
    }

    /**
     * Academic Administrator authorization.
     */
    private function authorizeAcademic(Request $request): void
    {
        abort_unless(
            $request->user()->hasRole(
                RoleEnum::ACADEMIC_ADMINISTRATOR->value
            ),
            403,
        );
    }
}
