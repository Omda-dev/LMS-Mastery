<?php

namespace App\Http\Resources;

use App\Enums\RoleEnum;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AttemptAnswerResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $isStudent = $request->user()?->hasRole(RoleEnum::STUDENT->value);
        $released = $this->attempt?->released_at !== null;

        $payload = [
            'id' => $this->id,
            'form_item_id' => $this->form_item_id,
            'assessment_form_question_id' => $this->assessment_form_question_id,
            'question_version_id' => $this->question_version_id,
            'answer' => $this->answer,
            'grading_status' => $this->grading_status?->value ?? $this->grading_status,
        ];

        if ($this->relationLoaded('attempt')) {
            $student = $this->attempt?->student;
            $payload['attempt_id'] = $this->attempt?->id;
            $payload['assessment_title'] = $this->attempt?->assessment?->title;
            $payload['student'] = [
                'name' => $student?->full_name ?: $student?->user?->name,
                'email' => $student?->user?->email,
            ];
        }

        if (! $isStudent || $released) {
            $payload['marks_awarded'] = $this->marks_awarded;
            $payload['feedback'] = $this->feedback;
            $payload['graded_at'] = $this->graded_at?->toISOString();
        }

        return $payload;
    }
}
