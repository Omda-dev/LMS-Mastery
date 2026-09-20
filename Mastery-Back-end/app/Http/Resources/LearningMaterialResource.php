<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class LearningMaterialResource extends JsonResource
{
    public function toArray($request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'title' => $this->name,
            'original_name' => $this->original_name,
            'type' => strtoupper(pathinfo($this->original_name, PATHINFO_EXTENSION)),
            'mime_type' => $this->mime_type,
            'size_bytes' => $this->size_bytes,
            'size' => $this->formattedSize(),
            'diploma' => $this->diploma ?: $this->diplomaNode?->title,
            'diploma_node_id' => $this->diploma_node_id,
            'course' => $this->diploma ?: $this->diplomaNode?->title,
            'session' => $this->session ?: $this->sessionNode?->title,
            'session_node_id' => $this->session_node_id,
            'topic_id' => $this->topic_id,
            'topic' => $this->topic?->name,
            'group' => $this->group?->name,
            'group_id' => $this->group_id,
            'status' => ucfirst($this->status),
            'processing_error' => $this->processing_error,
            'deletion_status' => $this->deletion_requested_at ? 'requested' : 'none',
            'deletion_requested_at' => $this->deletion_requested_at?->toISOString(),
            'uploader' => $this->whenLoaded('uploader', fn () => [
                'id' => $this->uploader?->id,
                'name' => $this->uploader?->name,
            ]),
            'uploader_name' => $this->uploader?->name,
            'reviewer' => $this->whenLoaded('reviewer', fn () => $this->reviewer ? [
                'id' => $this->reviewer->id,
                'name' => $this->reviewer->name,
            ] : null),
            'reviewer_name' => $this->reviewer?->name,
            'reviewed_at' => $this->reviewed_at?->toISOString(),
            'deletion_requester' => $this->whenLoaded('deletionRequester', fn () => $this->deletionRequester ? [
                'id' => $this->deletionRequester->id,
                'name' => $this->deletionRequester->name,
            ] : null),
            'permissions' => [
                'update' => $request->user()?->can('update', $this->resource) ?? false,
                'delete' => $request->user()?->can('delete', $this->resource) ?? false,
                'approve' => $request->user()?->can('approve', $this->resource) ?? false,
            ],
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }

    private function formattedSize(): string
    {
        if ($this->size_bytes >= 1024 * 1024) {
            return number_format($this->size_bytes / (1024 * 1024), 1).' MB';
        }

        return number_format($this->size_bytes / 1024, 1).' KB';
    }
}
