<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class SubmissionResource extends JsonResource
{
    public function toArray($request): array
    {
        return [
            'id' => $this->id,
            'assignment' => $this->whenLoaded('assignment'),
            'student_id' => $this->student_id,
            'status' => $this->status,
            'content' => $this->content,
            'attachment_url' => $this->attachment_url,
            'grade' => $this->grade,
            'feedback' => $this->feedback,
            'submitted_at' => $this->submitted_at?->toISOString(),
            'graded_at' => $this->graded_at?->toISOString(),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
