<?php

namespace App\Actions\Groups;

use App\Enums\GroupType;
use App\Enums\GroupStatus;
use App\Models\MasteryGroup;
use App\Models\SmartGroupRule;
use App\Services\SmartGroupRuleValidator;
use Illuminate\Support\Facades\DB;

class CreateSmartGroup
{
    public function __construct(
        private readonly SmartGroupRuleValidator $validator,
    ) {
    }

    /**
     * @param  array<string, mixed>|null  $ruleDefinition  Null for a manually-curated
     *                                                      group with no automatic rule.
     */
    public function handle(
        array $groupData,
        ?array $ruleDefinition = null,
    ): MasteryGroup {
        $hasRule = $ruleDefinition !== null && ($ruleDefinition['conditions'] ?? []) !== [];

        if ($hasRule) {
            $this->validator->validate($ruleDefinition);
        }

        return DB::transaction(
            function () use (
                $groupData,
                $ruleDefinition,
                $hasRule
            ) {
                $group = MasteryGroup::query()->create([
                    'name' => $groupData['name'],
                    'purpose' => $groupData['purpose'] ?? null,
                    'type' => GroupType::SMART,
                    'status' => GroupStatus::PENDING_APPROVAL,
                    'source' => $groupData['source'] ?? 'instructor',
                    'delivery_scope_id' => $groupData['delivery_scope_id'] ?? null,
                    'focus_topic_id' => $groupData['focus_topic_id']
                        ?? collect($ruleDefinition['conditions'] ?? [])->pluck('topic_id')->filter()->first(),
                    'target_session_ids' => $groupData['target_session_ids'] ?? null,
                    'created_by' => $groupData['created_by'] ?? auth()->id() ?? \App\Models\User::query()->value('id'),
                ]);

                if ($hasRule) {
                    SmartGroupRule::query()->create([
                        'group_id' => $group->id,
                        'version' => 1,
                        'rule_definition' => $ruleDefinition,
                        'is_active' => true,
                    ]);
                }

                return $group->load(
                    'smartGroupRules'
                );
            }
        );
    }
}
