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
            'parent_topic_id' => $this->parent_topic_id,
            'name' => $this->name,
            'kind' => $this->kind,
            'status' => $this->status,
            'display_order' => $this->display_order,
            'retired_at' => $this->retired_at?->toISOString(),
            'children' => TopicResource::collection($this->whenLoaded('children')),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
