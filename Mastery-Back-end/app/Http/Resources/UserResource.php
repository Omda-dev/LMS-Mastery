<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class UserResource extends JsonResource
{
    public function toArray($request): array
    {
        $this->resource->loadMissing(['academicScopeAssignments.diplomaNode', 'academicScopeAssignments.group']);
        $scopes = $this->academicScopeAssignments
            ->filter(fn ($scope) => $scope->diploma_node_id
                && $scope->group_id
                && $scope->diplomaNode
                && $scope->group
                && $scope->group->isAssignable())
            ->sortBy(fn ($scope) => [$scope->diploma_node_id, $scope->group_id])
            ->values()
            ->map(fn ($scope) => [
                'diploma_node_id' => $scope->diploma_node_id,
                'diploma' => $scope->diplomaNode?->title,
                'group_id' => $scope->group_id,
                'group' => $scope->group?->name,
            ]);
        $scope = $scopes->first();

        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'country_code' => $this->country_code,
            'phone_number' => $this->phone_number,
            'location' => $this->location,
            'bio' => $this->bio,
            'avatar_url' => $this->avatar_url,
            'status' => $this->status ?? 'active',
            'roles' => $this->getRoleNames()->values()->all(),
            'role' => $this->getPrimaryRoleName(),
            'academic_scope' => $scope ? [
                'diploma_node_id' => $scope['diploma_node_id'],
                'diploma' => $scope['diploma'],
                'group_id' => $scope['group_id'],
                'group' => $scope['group'],
            ] : null,
            'academic_scopes' => $scopes,
            'email_verified_at' => $this->email_verified_at?->toISOString(),
            'last_login_at' => $this->last_login_at?->toISOString(),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
