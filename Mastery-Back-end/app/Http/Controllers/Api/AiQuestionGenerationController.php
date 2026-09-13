<?php

namespace App\Http\Controllers\Api;

use App\Enums\QuestionStatus;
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
 * immediately as canonical Question rows (source = ai, status = draft) —
 * they do NOT enter the QuestionReview queue yet. This mirrors the direct
 * Question Bank generation-acceptance workflow (DirectQuestionGenerationController):
 * the generating Instructor/Academic previews each result in the frontend's
 * results screen and may Edit it (QuestionController::update()) or Approve
 * it (QuestionController::acceptGenerated(), draft -> in_review — "generation
 * acceptance", NOT governance approval). Only once a question is accepted
 * does it reach QuestionReviewController's queue; only Content Reviewer/
 * Academic Administrator governance review (unchanged) can move it from
 * in_review to approved/rejected.
 *
 * The endpoint owns a stable Laravel response shape; the raw FastAPI body is
 * never exposed.
 *
 * Marks audit (reverted, see QuestionBankImporter): an earlier revision of
 * this endpoint called the AI's allocate-marks algorithm and wrote its
 * per-question result onto each newly created Question's own `mark`/
 * `default_points` — permanently. That is now understood to be the wrong
 * place for an assessment-specific number: `questions.mark`/`default_points`
 * is a bank-wide BASE/DEFAULT value shared by every assessment that ever
 * reuses this question (via DeterministicAssemblyService's pool selection),
 * not a property of "the request that happened to create it". Writing
 * Assessment A's allocation there would have permanently biased this
 * question's weight for every future assembly, including Assessment B's —
 * exactly the behaviour the product does not want. Newly imported questions
 * now keep the AI's own per-question `mark` (QuestionBankQuestionMapper),
 * identical to every other import path (manual authoring, direct Question
 * Bank generation). The authoritative, assessment-specific mark for a
 * question actually delivered in a form is (and always was)
 * `assessment_form_questions.points` / `question_snapshot.marks` — frozen at
 * assembly time by DeterministicAssemblyService (untouched) and read by
 * GradingService — independent of this question row and immune to it being
 * edited later. The standalone "Suggest marks" panel in AssessmentBuilder.jsx
 * (AllocateMarksController) remains the supported, already-advisory way to
 * consult the AI's allocator when manually authoring/assigning marks.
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

        // 4. Import inline from the response, as DRAFT — generation-acceptance
        //    workflow (see class docblock): the generating user previews,
        //    edits and accepts each candidate before it ever reaches
        //    QuestionReview. Each imported question keeps the AI's own
        //    per-question mark as its bank-wide base/default — never an
        //    assessment-specific allocation (see class docblock above).
        $result = $this->importer->import($aiResponse, $plan, $request->user(), QuestionStatus::DRAFT);

        // Nothing new, but only because everything was already imported — a no-op,
        // not a failure. QuestionReview/generation-acceptance still own those
        // existing rows, whatever status they are already at.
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
            'Questions generated — edit or accept each one to send it to review',
            201,
        );
    }

}
