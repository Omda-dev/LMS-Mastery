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
            'report' => $this->report_path ? [
                'name' => $this->report_original_name,
                'mime_type' => $this->report_mime_type,
                'size_bytes' => $this->report_size_bytes,
            ] : null,
            'sql_content' => $this->sql_content,
            'grade' => $this->grade,
            'feedback' => $this->feedback,
            'submitted_at' => $this->submitted_at?->toISOString(),
            'graded_at' => $this->graded_at?->toISOString(),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
