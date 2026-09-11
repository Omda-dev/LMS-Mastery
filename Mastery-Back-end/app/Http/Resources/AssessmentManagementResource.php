<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class AssessmentManagementResource extends JsonResource
{
    public function toArray($request): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'type' => $this->type->value,
            'is_graded' => $this->isGraded(),
            'status' => $this->status,
            'rejection_reason' => $this->rejection_reason,
            'reviewed_at' => $this->reviewed_at?->toISOString(),
            'personalization_enabled' => $this->personalization_enabled,
            'form_count' => $this->form_count,
            'randomize_item_order' => $this->randomize_item_order,
            'randomize_option_order' => $this->randomize_option_order,
            'duration_minutes' => $this->duration_minutes,
            'available_from' => $this->available_from?->toISOString(),
            'last_allowed_start' => $this->last_allowed_start?->toISOString(),
            'attempt_limit' => $this->attempt_limit,
            'result_selection_rule' => $this->result_selection_rule,
            'result_release_mode' => $this->result_release_mode,
            'scheduled_release_at' => $this->scheduled_release_at?->toISOString(),
            'creator' => $this->whenLoaded('creator', fn () => [
                'id' => $this->creator->id,
                'name' => $this->creator->name,
            ]),
            'groups' => $this->whenLoaded('groups', fn () => $this->groups->map(fn ($group) => [
                'id' => $group->id,
                'name' => $group->name,
            ])->values()->all()),
            'group_ids' => $this->whenLoaded('groups', fn () => $this->groups->pluck('id')->values()->all()),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
