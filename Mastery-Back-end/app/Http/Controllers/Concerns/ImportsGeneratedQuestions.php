<?php

namespace App\Http\Controllers\Concerns;

use App\Http\Resources\AiGeneratedQuestionResource;
use App\Services\AI\QuestionBankImportResult;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Shared frontend response shaping for direct AI question generation
 * (DirectQuestionGenerationController only — the assessment-driven endpoint
 * builds its own response inline). One normalization model for the frontend:
 *
 *   201  {counts, skipped, questions:[…]}          new questions imported (as DRAFT —
 *                                                   see DirectQuestionGenerationController's
 *                                                   class docblock; not yet "queued for review")
 *   200  {counts, skipped, questions:[]}            nothing new — everything was
 *                                                   already imported (benign no-op)
 *   422  {reason: nothing_imported, counts, skipped}  the service returned nothing usable
 */
trait ImportsGeneratedQuestions
{
    /**
     * @param  array<string, mixed>  $quota  DirectQuestionGenerationController's
     *   post-generation AiGenerationQuotaService::status() snapshot, merged in
     *   under a `quota` key so the frontend can sync its display from the same
     *   response rather than a second round-trip. Empty for any other caller
     *   of this trait (none currently exist) — omitted from the payload entirely then.
     */
    protected function respondWithGeneratedQuestions(QuestionBankImportResult $result, Request $request, array $quota = []): JsonResponse
    {
        $quotaField = $quota !== [] ? ['quota' => $quota] : [];

        if ($result->isBenignNoop()) {
            return $this->success(
                array_merge($result->counts(), ['skipped' => $result->skipped, 'questions' => []], $quotaField),
                'No new questions imported — every generated question was already imported.',
                200,
            );
        }

        if ($result->isEmpty()) {
            return $this->error(
                'The AI Question Bank returned no questions that could be imported.',
                422,
                array_merge(['reason' => 'nothing_imported'], $result->counts(), ['skipped' => $result->skipped], $quotaField),
            );
        }

        return $this->success(
            array_merge($result->counts(), [
                'skipped' => $result->skipped,
                'questions' => AiGeneratedQuestionResource::collection($result->imported)->resolve($request),
            ], $quotaField),
            'Questions generated — edit or accept each one to send it to review',
            201,
        );
    }
}
