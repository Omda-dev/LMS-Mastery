<?php

namespace App\Http\Controllers\Concerns;

use App\Http\Resources\AiGeneratedQuestionResource;
use App\Services\AI\QuestionBankImportResult;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Shared frontend response shaping for AI Question Bank generation endpoints
 * (assessment-driven and direct). One normalization model for the frontend:
 *
 *   201  {counts, skipped, questions:[…]}          new questions imported
 *   200  {counts, skipped, questions:[]}            nothing new — everything was
 *                                                   already imported (benign no-op)
 *   422  {reason: nothing_imported, counts, skipped}  the service returned nothing usable
 */
trait ImportsGeneratedQuestions
{
    protected function respondWithGeneratedQuestions(QuestionBankImportResult $result, Request $request): JsonResponse
    {
        if ($result->isBenignNoop()) {
            return $this->success(
                array_merge($result->counts(), ['skipped' => $result->skipped, 'questions' => []]),
                'No new questions imported — every generated question was already imported.',
                200,
            );
        }

        if ($result->isEmpty()) {
            return $this->error(
                'The AI Question Bank returned no questions that could be imported.',
                422,
                array_merge(['reason' => 'nothing_imported'], $result->counts(), ['skipped' => $result->skipped]),
            );
        }

        return $this->success(
            array_merge($result->counts(), [
                'skipped' => $result->skipped,
                'questions' => AiGeneratedQuestionResource::collection($result->imported)->resolve($request),
            ]),
            'Questions generated and queued for review',
            201,
        );
    }
}
