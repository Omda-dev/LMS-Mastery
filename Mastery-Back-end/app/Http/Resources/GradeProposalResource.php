<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class GradeProposalResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $answer = $this->answer;
        $attempt = $answer?->attempt;
        $student = $attempt?->student;

        return [
            'id' => $this->id,
            'attempt_answer_id' => $this->attempt_answer_id,
            'model_version' => $this->model_version,
            'proposed_marks' => $this->proposed_marks,
            // The authoritative maximum, derived the same way everywhere
            // else in this integration (assessment_form_questions.points) —
            // NEVER the AI's own max_mark, which is validation-only and is
            // not even persisted. Exposed so the instructor can see the
            // proposal in context without trusting anything AI-supplied.
            'max_mark' => $answer?->authoritativeMaxMark(),
            'confidence' => $this->confidence,
            'justification' => $this->justification,
            'why' => $this->justification,
            'status' => $this->status?->value ?? $this->status,
            'student' => $student ? [
                'name' => $student->full_name ?: $student->user?->name,
                'email' => $student->user?->email,
            ] : null,
            'assessment' => $attempt?->assessment ? [
                'id' => $attempt->assessment->id,
                'title' => $attempt->assessment->title,
            ] : null,
            'question_type' => $answer?->deliveredQuestionType()?->value,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            'decisions' => GradeProposalDecisionResource::collection(
                $this->whenLoaded('decisions')
            ),
        ];
    }
}
