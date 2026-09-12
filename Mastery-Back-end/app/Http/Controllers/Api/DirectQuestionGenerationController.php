<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\QuestionBankGenerationException;
use App\Exceptions\QuestionBankServiceException;
use App\Exceptions\QuestionBankTargetException;
use App\Http\Controllers\Concerns\ImportsGeneratedQuestions;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Question\DirectGenerateQuestionsRequest;
use App\Models\Question;
use App\Services\AI\QuestionBankClient;
use App\Services\AI\QuestionBankGenerationRequestBuilder;
use App\Services\AI\QuestionBankImporter;
use App\Services\AI\QuestionBankUserSync;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/**
 * POST /api/questions/generate
 *
 * Direct AI question generation for the Question Bank UI — body-driven, no
 * assessment. Phase QB-UX-3: one or more Topics, each with its own difficulty
 * counts and session scope (all Topics must share one diploma — see
 * QuestionBankGenerationRequestBuilder::resolveSingleDiploma()). Same
 * services, same importer, same governance as the assessment-driven
 * endpoint: generated questions land as source = ai, status = in_review and
 * enter the existing QuestionReview queue.
 */
class DirectQuestionGenerationController extends Controller
{
    use ImportsGeneratedQuestions;

    public function __construct(
        private readonly QuestionBankGenerationRequestBuilder $builder,
        private readonly QuestionBankUserSync $userSync,
        private readonly QuestionBankClient $client,
        private readonly QuestionBankImporter $importer,
    ) {
    }

    public function generate(DirectGenerateQuestionsRequest $request): JsonResponse
    {
        // Canonical question-creation authorization (QuestionPolicy::create:
        // content.create + Instructor|Academic Administrator — no System
        // Administrator, no Content Reviewer).
        Gate::authorize('create', Question::class);

        // 1. Resolve every selected topic to the exact AI request. Also
        //    validates every topic shares one diploma and that every
        //    requested session belongs to its own topic's module (the
        //    per-topic session membership check already ran in the
        //    FormRequest; this also catches the topic-resolution failures
        //    that need live module-ingestion data the request doesn't have).
        try {
            $plan = $this->builder->forDirectRequest(
                (array) $request->input('academic_context.topics', []),
                (array) $request->input('types'),
            );
        } catch (QuestionBankGenerationException $e) {
            return $this->error($e->getMessage(), 422, array_merge(['reason' => $e->reason], $e->details));
        } catch (QuestionBankTargetException $e) {
            return $this->error($e->getMessage(), 422, ['reason' => $e->reason]);
        }

        // 2. Diploma-scope authorization + compat sync, only after the context is known.
        try {
            $this->userSync->prepare($request->user(), $plan->diploma);
        } catch (AuthorizationException $e) {
            return $this->error($e->getMessage(), 403, ['reason' => 'unauthorized_diploma']);
        }

        // 3. Call the service (shared client, no retry).
        try {
            $aiResponse = $this->client->generate($plan->payload, (int) $request->user()->id);
        } catch (QuestionBankServiceException $e) {
            return $this->error($e->getMessage(), $e->status, ['reason' => $e->reason]);
        }

        // 4. Import inline (shared importer, shared governance rules).
        $result = $this->importer->import($aiResponse, $plan, $request->user());

        return $this->respondWithGeneratedQuestions($result, $request);
    }
}
