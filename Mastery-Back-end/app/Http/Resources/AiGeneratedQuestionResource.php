<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The canonical QuestionResource shape plus the AI Question Bank link, used only
 * by the generate-questions endpoint response. Keeps that endpoint's payload
 * aligned with the rest of the question API without touching the shared
 * QuestionResource (which the QuestionReview UI depends on).
 */
class AiGeneratedQuestionResource extends JsonResource
{
    public function toArray($request): array
    {
        return array_merge(
            (new QuestionResource($this->resource))->toArray($request),
            ['ai_question_id' => $this->ai_question_id],
        );
    }
}
