<?php

namespace App\Http\Controllers\Api;

use App\Enums\QuestionStatus;
use App\Exceptions\AiGenerationQuotaExceededException;
use App\Exceptions\QuestionBankGenerationException;
use App\Exceptions\QuestionBankServiceException;
use App\Exceptions\QuestionBankTargetException;
use App\Http\Controllers\Concerns\ImportsGeneratedQuestions;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Question\DirectGenerateQuestionsRequest;
use App\Http\Resources\AiGeneratedQuestionResource;
use App\Models\Question;
use App\Services\AI\AiGenerationQuotaService;
use App\Services\AI\QuestionBankClient;
use App\Services\AI\QuestionBankGenerationRequestBuilder;
use App\Services\AI\QuestionBankImporter;
use App\Services\AI\QuestionBankImportResult;
use App\Services\AI\QuestionBankUserSync;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * POST /api/questions/generate
 *
 * Direct AI question generation for the Question Bank UI — body-driven, no
 * assessment. Phase QB-UX-3: one or more Topics, each with its own difficulty
 * counts and session scope (all Topics must share one diploma — see
 * QuestionBankGenerationRequestBuilder::resolveSingleDiploma()). Same
 * services, same importer as the assessment-driven endpoint, but a
 * DELIBERATELY DIFFERENT initial status: generated questions land as
 * source = ai, status = DRAFT (not in_review) — this is the "generation
 * acceptance" workflow (see QuestionController::acceptGenerated()). The
 * generating Instructor/Academic reviews/edits each one in
 * GenerateWithAiModal's results screen and explicitly accepts the ones they
 * want, which is what actually moves a question into the governance
 * QuestionReview queue (draft -> in_review). A question never touched in the
 * modal simply stays draft — never silently deleted, never governance-
 * approved. This is intentionally NOT the same initial status
 * AiQuestionGenerationController (assessment-blueprint-driven generation)
 * uses — that endpoint is unchanged and still imports straight to in_review.
 */
class DirectQuestionGenerationController extends Controller
{
    use ImportsGeneratedQuestions;

    public function __construct(
        private readonly QuestionBankGenerationRequestBuilder $builder,
        private readonly QuestionBankUserSync $userSync,
        private readonly QuestionBankClient $client,
        private readonly QuestionBankImporter $importer,
        private readonly AiGenerationQuotaService $quota,
    ) {
    }

    /**
     * GET /api/questions/ai-generation-quota
     *
     * Server-authoritative quota status for the "Generate with AI" modal/
     * button on page load and refresh — never derived from localStorage/
     * sessionStorage/a frontend timer (see AiGenerationQuotaService).
     */
    public function quota(Request $request): JsonResponse
    {
        Gate::authorize('create', Question::class);

        return $this->success($this->quota->status((int) $request->user()->id), 'AI generation quota retrieved successfully');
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

        $userId = (int) $request->user()->id;
        $requested = $plan->totalRequested;

        // 3. Reserve the full requested count against the 5-per-60s quota
        //    BEFORE the slow AI call — this is what makes two concurrent
        //    requests race-safe (see AiGenerationQuotaService). Neither a
        //    validation failure nor an authorization failure above ever
        //    reaches this line, so neither consumes quota.
        try {
            $reservation = $this->quota->reserve($userId, $requested);
        } catch (AiGenerationQuotaExceededException $e) {
            return $this->error($e->getMessage(), 429, ['reason' => 'ai_generation_quota_exceeded', 'quota' => $e->toArray()]);
        }

        // 4. Call the service (shared client, no retry).
        try {
            $aiResponse = $this->client->generate($plan->payload, $userId);
            $result = $this->importer->import($aiResponse, $plan, $request->user(), QuestionStatus::DRAFT);
        } catch (QuestionBankServiceException $e) {
            // The reservation must not survive a failed call — quota is only
            // ever spent for a successful generation.
            $this->quota->release($userId, $requested, $reservation['reset_at']);

            return $this->error($e->getMessage(), $e->status, ['reason' => $e->reason]);
        } catch (\Throwable $e) {
            $this->quota->release($userId, $requested, $reservation['reset_at']);
            Log::error('[QuestionBank] unexpected direct generation failure', ['error' => $e->getMessage()]);

            return $this->error('Failed to generate questions. Please try again.', 500, ['reason' => 'unexpected_error']);
        }

        // If no questions were actually generated or imported, release the entire reservation
        // so the user is never locked out on a blank or failed generation.
        if ($result->generated <= 0) {
            $this->quota->release($userId, $requested, $reservation['reset_at']);
        } else {
            // Hand back whatever the AI service did not actually generate —
            // `used` must reflect the real generated count, not the request.
            $shortfall = $requested - $result->generated;
            if ($shortfall > 0) {
                $this->quota->release($userId, $shortfall, $reservation['reset_at']);
            }
            // Cooldown starts NOW: from the moment generation successfully finishes
            // and questions appear to the user.
            $this->quota->startCooldown($userId, $reservation['reset_at']);
        }

        return $this->respondWithGeneratedQuestions($result, $request, $this->quota->status($userId));
    }

    /**
     * POST /api/questions/generate-stream
     *
     * Integration-audit Step 7: the streaming counterpart to generate()
     * above — same request contract (DirectGenerateQuestionsRequest, all 7
     * canonical types), same authorization, same builder/importer. Plan
     * resolution and diploma-scope authorization run BEFORE the SSE
     * response starts, so a genuinely invalid request still gets a normal
     * 422/403 JSON error exactly like the synchronous endpoint — only
     * failures while the AI stream itself is open (unreachable, timeout,
     * upstream error) become an `error` SSE event instead of an HTTP status
     * change, since headers are already committed to `text/event-stream` by
     * then.
     *
     * The frontend never sees the AI's own wire format: every progress
     * event is re-emitted close to verbatim (informational only, carries no
     * governance data), but the terminal `completed` event is rebuilt from
     * Laravel's own QuestionBankImporter result — the exact same shape
     * generate() returns — so Laravel's `questions` table stays the single
     * source of truth for the streaming path too.
     */
    public function stream(DirectGenerateQuestionsRequest $request): HttpResponse
    {
        Gate::authorize('create', Question::class);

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

        try {
            $this->userSync->prepare($request->user(), $plan->diploma);
        } catch (AuthorizationException $e) {
            return $this->error($e->getMessage(), 403, ['reason' => 'unauthorized_diploma']);
        }

        $user = $request->user();
        $userId = (int) $user->id;
        $importer = $this->importer;
        $client = $this->client;
        $quota = $this->quota;
        $requested = $plan->totalRequested;

        // Same reserve-before-the-slow-call approach as generate() — and
        // still a normal JSON 429 (not an SSE event) when it fails, because
        // this runs before the stream response is opened. See this method's
        // own docblock on why that split (JSON vs. SSE error) exists.
        try {
            $reservation = $quota->reserve($userId, $requested);
        } catch (AiGenerationQuotaExceededException $e) {
            return $this->error($e->getMessage(), 429, ['reason' => 'ai_generation_quota_exceeded', 'quota' => $e->toArray()]);
        }
        $resetAt = $reservation['reset_at'];

        return response()->stream(function () use ($plan, $userId, $user, $importer, $client, $quota, $requested, $resetAt) {
            // Each `flush()` below pushes the current output buffer level
            // (whatever it is — php.ini's default buffer, none, or a test
            // harness's own ob_start()) straight through, so every frame
            // reaches the client immediately without waiting for the whole
            // callback to finish. Deliberately NOT popping buffer levels
            // here (e.g. via ob_end_flush()) — that would fight a caller
            // (like Laravel's own TestResponse::streamedContent()) that
            // wrapped this callback in its own ob_start() to capture output.
            if (function_exists('ob_implicit_flush')) {
                ob_implicit_flush(true);
            }
            // Generation can legitimately run for minutes; do not let PHP's
            // own execution-time limit cut the stream short independently of
            // QuestionBankClient's own HTTP timeout.
            set_time_limit(0);

            $emit = static function (array $event): void {
                echo 'data: '.json_encode($event)."\n\n";
                @flush();
            };

            try {
                $client->stream($plan->payload, $userId, function (array $event) use ($emit, $plan, $importer, $user, $quota, $userId, $requested, $resetAt): void {
                    $status = $event['status'] ?? null;

                    if ($status === 'completed') {
                        // Same draft-first semantics as generate() above — see
                        // this class's docblock. Streaming and non-streaming
                        // direct generation must stay aligned.
                        $result = $importer->import($event, $plan, $user, QuestionStatus::DRAFT);

                        // If no questions were actually generated or imported, release the entire reservation
                        // so the user is never locked out on a blank or failed generation.
                        if ($result->generated <= 0) {
                            $quota->release($userId, $requested, $resetAt);
                        } else {
                            // Hand back whatever the AI did not actually generate
                            // — `used` must reflect the real generated count.
                            $shortfall = $requested - $result->generated;
                            if ($shortfall > 0) {
                                $quota->release($userId, $shortfall, $resetAt);
                            }
                            // Cooldown starts NOW: from the moment generation successfully finishes
                            // and questions appear to the user.
                            $quota->startCooldown($userId, $resetAt);
                        }

                        $emit($this->completedEventPayload($result, $quota->status($userId)));

                        return;
                    }

                    if ($status === 'error') {
                        // The AI's own message can be arbitrarily detailed
                        // (str(exception)) — never forward it verbatim, only
                        // log it, matching generate()'s badResponse() policy.
                        Log::warning('[QuestionBank] upstream generate-stream reported an error', [
                            'message' => $event['message'] ?? null,
                        ]);
                        // The reservation must not survive a failed generation.
                        $quota->release($userId, $requested, $resetAt);
                        $emit(['status' => 'error', 'progress' => 100, 'reason' => 'upstream_error', 'message' => 'Question Bank generation failed. Try again shortly.']);

                        return;
                    }

                    $emit($event);
                });
            } catch (QuestionBankServiceException $e) {
                $quota->release($userId, $requested, $resetAt);
                $emit(['status' => 'error', 'progress' => 100, 'reason' => $e->reason, 'message' => $e->getMessage()]);
            } catch (\Throwable $e) {
                $quota->release($userId, $requested, $resetAt);
                Log::error('[QuestionBank] unexpected generate-stream failure', ['error' => $e->getMessage()]);
                $emit(['status' => 'error', 'progress' => 100, 'reason' => 'unexpected_error', 'message' => 'Question Bank generation failed unexpectedly.']);
            }
        }, 200, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache',
            'Connection' => 'keep-alive',
            // Disables response buffering on a reverse proxy (e.g. nginx) sitting
            // in front of Laravel, mirroring the AI service's own SSE headers.
            'X-Accel-Buffering' => 'no',
        ]);
    }

    /**
     * Same three-outcome shape as ImportsGeneratedQuestions::respondWithGeneratedQuestions()
     * (benign no-op / nothing imported / imported), but as a plain array
     * tagged with an SSE `status` envelope instead of an HTTP JsonResponse —
     * this is the terminal event the frontend's shared normalizeGenerationResult()
     * parses identically to the synchronous endpoint's response body.
     */
    /** @param  array<string, mixed>  $quota  AiGenerationQuotaService::status() snapshot, post-release */
    private function completedEventPayload(QuestionBankImportResult $result, array $quota = []): array
    {
        $quotaField = $quota !== [] ? ['quota' => $quota] : [];

        if ($result->isBenignNoop()) {
            return array_merge(['status' => 'completed', 'progress' => 100], $result->counts(), [
                'message' => 'No new questions imported — every generated question was already imported.',
                'skipped' => $result->skipped,
                'questions' => [],
            ], $quotaField);
        }

        if ($result->isEmpty()) {
            return array_merge(['status' => 'error', 'progress' => 100, 'reason' => 'nothing_imported'], $result->counts(), [
                'message' => 'The AI Question Bank returned no questions that could be imported.',
                'skipped' => $result->skipped,
            ], $quotaField);
        }

        return array_merge(['status' => 'completed', 'progress' => 100], $result->counts(), [
            'message' => 'Questions generated — edit or accept each one to send it to review',
            'skipped' => $result->skipped,
            'questions' => AiGeneratedQuestionResource::collection($result->imported)->resolve(request()),
        ], $quotaField);
    }
}
