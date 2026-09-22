<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class TopicResource extends JsonResource
{
    public function toArray($request): array
    {
        return [
            'id' => $this->id,
            'diploma_node_id' => $this->diploma_node_id,
            'academic_group_id' => $this->academic_group_id,
            'academic_group_name' => $this->whenLoaded(
                'academicGroup',
                fn () => $this->academicGroup?->name,
            ),
            'course_node_id' => $this->course_node_id,
            'course_name' => $this->whenLoaded(
                'courseNode',
                fn () => $this->courseNode?->title,
            ),
            'session_node_id' => $this->session_node_id,
            'session_name' => $this->whenLoaded(
                'sessionNode',
                fn () => $this->sessionNode?->title,
            ),
            'parent_topic_id' => $this->parent_topic_id,
            'name' => $this->name,
            'kind' => $this->kind,
            'status' => $this->status,
            'display_order' => $this->display_order,
            'retired_at' => $this->retired_at?->toISOString(),
            'questions_count' => (int) ($this->questions_count ?? 0),
            'approved_questions_count' => (int) ($this->approved_questions_count ?? 0),
            'mastery_records_count' => (int) ($this->mastery_records_count ?? 0),
            'plan_items_count' => (int) ($this->plan_items_count ?? 0),
            'children' => TopicResource::collection($this->whenLoaded('children')),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
