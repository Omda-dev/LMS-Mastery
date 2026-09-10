<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\QuestionBankGenerationException;
use App\Exceptions\QuestionBankServiceException;
use App\Http\Controllers\Controller;
use App\Http\Resources\AiGeneratedQuestionResource;
use App\Models\Assessment;
use App\Services\AI\QuestionBankClient;
use App\Services\AI\QuestionBankGenerationRequestBuilder;
use App\Services\AI\QuestionBankImporter;
use App\Services\AI\QuestionBankUserSync;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * POST /api/assessments/{assessment}/generate-questions
 *
 * Instructor / Academic Administrator triggers AI question generation for a
 * graded assessment's saved blueprint. The generated questions are imported
 * immediately (source = ai, status = in_review) and enter the existing
 * QuestionReview queue — no second approval flow, no direct frontend -> AI call.
 *
 * The endpoint owns a stable Laravel response shape; the raw FastAPI body is
 * never exposed.
 */
class AiQuestionGenerationController extends Controller
{
    public function __construct(
        private readonly QuestionBankGenerationRequestBuilder $builder,
        private readonly QuestionBankUserSync $userSync,
        private readonly QuestionBankClient $client,
        private readonly QuestionBankImporter $importer,
    ) {
    }

    public function generate(Request $request, Assessment $assessment): JsonResponse
    {
        // Can this user operate on this assessment? (AssessmentPolicy::update:
        // Academic Administrator always, Instructor only for their own assessment.)
        Gate::authorize('update', $assessment);

        // 1. Blueprint -> exact AI request (also validates: graded, complete,
        //    single diploma, supported types, every topic resolvable).
        try {
            $plan = $this->builder->forAssessment($assessment);
        } catch (QuestionBankGenerationException $e) {
            return $this->error($e->getMessage(), 422, array_merge(['reason' => $e->reason], $e->details));
        }

        // 2. Diploma-scope authorization + compatibility-column sync, immediately
        //    before the call. Non-authoritative fields only.
        try {
            $this->userSync->prepare($request->user(), $plan->diploma);
        } catch (AuthorizationException $e) {
            return $this->error($e->getMessage(), 403, ['reason' => 'unauthorized_diploma']);
        }

        // 3. Call the service (no retry). Transport failures -> safe messages.
        try {
            $aiResponse = $this->client->generate($plan->payload, (int) $request->user()->id);
        } catch (QuestionBankServiceException $e) {
            return $this->error($e->getMessage(), $e->status, ['reason' => $e->reason]);
        }

        // 4. Import inline from the response.
        $result = $this->importer->import($aiResponse, $plan, $request->user());

        // Nothing new, but only because everything was already imported — a no-op,
        // not a failure. QuestionReview still owns those existing rows.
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
