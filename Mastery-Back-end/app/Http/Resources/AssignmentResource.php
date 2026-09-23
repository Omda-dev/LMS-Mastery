<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class AssignmentResource extends JsonResource
{
    public function toArray($request): array
    {
        $placement = $this->relationLoaded('placements') ? $this->placements->first() : null;
        $node = $placement?->academicNode;
        $path = collect([$node?->parent?->parent?->title, $node?->parent?->title, $node?->title])
            ->filter()->values()->implode(' / ');

        return [
            'id' => $this->id,
            'title' => $this->title,
            'description' => $this->description,
            'due_at' => $this->due_at?->toISOString(),
            'status' => $this->status,
            'academic_parent' => $node ? [
                'id' => $node->id,
                'level' => $node->level,
                'title' => $node->title,
                'path' => $path,
            ] : null,
            'targets' => $this->whenLoaded('targets'),
            'placements' => $this->whenLoaded('placements'),
            'submissions' => $this->whenLoaded('submissions'),
            'attachments' => AssignmentAttachmentResource::collection($this->whenLoaded('attachments')),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
