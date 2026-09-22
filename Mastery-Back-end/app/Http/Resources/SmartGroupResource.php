<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SmartGroupResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'type' => $this->type?->value ?? $this->type,
            'purpose' => $this->purpose,
            'status' => $this->status?->value ?? $this->status,
            'source' => $this->source ?? 'instructor',
            'target_session_ids' => $this->target_session_ids ?? [],
            'focus_topic' => $this->whenLoaded('focusTopic', fn () => $this->focusTopic ? ['id' => $this->focusTopic->id, 'name' => $this->focusTopic->name] : null),
            'created_by' => $this->whenLoaded('creator', fn () => $this->creator ? ['id' => $this->creator->id, 'name' => $this->creator->name, 'email' => $this->creator->email] : null),
            'review' => [
                'note' => $this->approval_note,
                'reviewed_at' => $this->reviewed_at?->toISOString(),
            ],
            'members_count' => $this->when(isset($this->smart_group_memberships_count), $this->smart_group_memberships_count),
            'rules' => $this->whenLoaded('smartGroupRules', fn () => $this->smartGroupRules->map(fn ($rule) => [
                'id' => $rule->id,
                'version' => $rule->version,
                'rule_definition' => $rule->rule_definition,
                'is_active' => $rule->is_active,
            ])->values()),
            'evaluations' => $this->whenLoaded('smartGroupEvaluations', fn () => $this->smartGroupEvaluations->map(fn ($evaluation) => [
                'id' => $evaluation->id,
                'rule_version' => $evaluation->rule_version,
                'trigger' => $evaluation->trigger,
                'status' => $evaluation->status,
                'matched_count' => $evaluation->matched_count,
            ])->values()),
            'memberships' => $this->whenLoaded('smartGroupMemberships', fn () => $this->smartGroupMemberships->map(fn ($membership) => [
                'id' => $membership->id,
                'student_id' => $membership->student_id,
                'student_name' => $membership->relationLoaded('student') ? $membership->student?->full_name : null,
                'source' => $membership->source,
                'added_by' => $membership->added_by,
                'evaluation_id' => $membership->evaluation_id,
                'matched_at' => $membership->matched_at,
            ])->values()),
        ];
    }
}
