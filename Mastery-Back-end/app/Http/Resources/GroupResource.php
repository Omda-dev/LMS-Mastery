<?php

namespace App\Http\Resources;

use App\Models\Group;
use Carbon\Carbon;
use Illuminate\Http\Resources\Json\JsonResource;

class GroupResource extends JsonResource
{
    public function toArray($request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'external_id' => $this->external_id,
            'diploma_id' => $this->academic_node_id,
            'diploma_node_id' => $this->academic_node_id,
            'start_date' => $this->start_date?->toDateString(),
            'end_date' => $this->end_date?->toDateString(),
            'status' => Group::normalizeLifecycleStatus($this->status),
            'student_count' => $this->assignedStudentCount(),
            'instructor_count' => $this->instructorAssignmentCount(),
            'can_activate' => $this->meetsActivationStaffing(),
            'diploma' => $this->when(
                $this->relationLoaded('academicNode') && $this->academicNode,
                fn () => [
                    'id' => $this->academicNode->id,
                    'name' => $this->academicNode->title,
                    'title' => $this->academicNode->title,
                    'status' => $this->academicNode->status,
                ]
            ),
            'pivot' => $this->whenPivotLoaded('enrollments', function () {
                return [
                    'id' => $this->pivot->id ?? null,
                    'status' => $this->pivot->status ?? null,
                    'enrolled_at' => $this->pivot->enrolled_at
                        ? Carbon::parse($this->pivot->enrolled_at)->toISOString()
                        : null,
                    'completed_at' => $this->pivot->completed_at
                        ? Carbon::parse($this->pivot->completed_at)->toISOString()
                        : null,
                ];
            }),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
