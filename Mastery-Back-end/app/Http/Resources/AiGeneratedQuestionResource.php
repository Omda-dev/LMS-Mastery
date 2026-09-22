<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The canonical QuestionResource shape plus the AI Question Bank link, used only
 * by the generate-questions endpoint response. Keeps that endpoint's payload
 * aligned with the rest of the question API without touching the shared
 * QuestionResource (which the QuestionReview UI depends on).
 *
 * `ai_question_id` is kept as a response field for API-shape stability, but
 * there is no longer a separate ai_question_id column — question_bank.id IS
 * the AI Question Bank identity (see QuestionBankImporter), so this is just
 * the row's own id.
 */
class AiGeneratedQuestionResource extends JsonResource
{
    public function toArray($request): array
    {
        return array_merge(
            (new QuestionResource($this->resource))->toArray($request),
            ['ai_question_id' => $this->id],
        );
    }
}
