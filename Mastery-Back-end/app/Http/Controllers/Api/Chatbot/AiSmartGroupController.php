<?php

namespace App\Http\Controllers\Api\Chatbot;

use App\Actions\Groups\CreateSmartGroup;
use App\Enums\GroupStatus;
use App\Enums\GroupType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\AI\StoreAiSmartGroupRequest;
use App\Http\Resources\SmartGroupResource;
use App\Models\MasteryGroup;
use App\Support\SmartGroupSignature;
use App\Enums\RoleEnum;
use App\Services\Notifications\InAppNotificationService;
use Illuminate\Http\JsonResponse;

/**
 * Inbound channel for the external AI service to propose Smart Groups. Proposals
 * land as `source=ai`, `status=pending_approval` and follow the same Academic
 * review -> evaluation -> membership pipeline as instructor-authored groups.
 */
class AiSmartGroupController extends Controller
{
    public function store(StoreAiSmartGroupRequest $request, CreateSmartGroup $action): JsonResponse
    {
        $definition = [
            'operator' => $request->validated('operator'),
            'conditions' => $request->validated('conditions'),
        ];

        $focusTopicId = $request->validated('focus_topic_id')
            ?: collect($definition['conditions'])->pluck('topic_id')->filter()->first();
        $deliveryScopeId = $request->validated('delivery_scope_id');

        if ($existing = $this->findDuplicate($definition, $focusTopicId, $deliveryScopeId)) {
            return $this->error(
                'A matching Smart Group proposal already exists.',
                409,
                ['group_id' => $existing->id, 'status' => $existing->status?->value ?? $existing->status],
            );
        }

        $group = $action->handle(
            [
                'name' => $request->validated('name'),
                'purpose' => $request->validated('purpose'),
                'source' => 'ai',
                'created_by' => $request->user()->id,
                'delivery_scope_id' => $deliveryScopeId,
                'focus_topic_id' => $focusTopicId,
            ],
            $definition,
        );

        app(InAppNotificationService::class)->sendToRoles(
            [RoleEnum::ACADEMIC_ADMINISTRATOR->value],
            'approval',
            'AI Smart Group needs review',
            "AI proposed {$group->name}. Review the rule and intended members.",
            'academic-smart-groups',
            ['groupId' => $group->id],
        );

        return $this->success(
            SmartGroupResource::make($group->load(['smartGroupRules', 'smartGroupMemberships.student', 'focusTopic', 'creator'])),
            'Smart Group proposal received and queued for Academic Administrator approval',
            201,
        );
    }

    private function findDuplicate(array $definition, ?string $focusTopicId, ?string $deliveryScopeId): ?MasteryGroup
    {
        $signature = SmartGroupSignature::for($definition);

        return MasteryGroup::query()
            ->where('type', GroupType::SMART->value)
            ->whereIn('status', [GroupStatus::PENDING_APPROVAL->value, GroupStatus::ACTIVE->value])
            ->when(
                $focusTopicId === null,
                fn ($query) => $query->whereNull('focus_topic_id'),
                fn ($query) => $query->where('focus_topic_id', $focusTopicId),
            )
            ->when(
                $deliveryScopeId === null,
                fn ($query) => $query->whereNull('delivery_scope_id'),
                fn ($query) => $query->where('delivery_scope_id', $deliveryScopeId),
            )
            ->with(['smartGroupRules' => fn ($query) => $query->where('is_active', true)])
            ->get()
            ->first(fn (MasteryGroup $group) => $group->smartGroupRules->contains(
                fn ($rule) => SmartGroupSignature::for((array) $rule->rule_definition) === $signature,
            ));
    }
}
