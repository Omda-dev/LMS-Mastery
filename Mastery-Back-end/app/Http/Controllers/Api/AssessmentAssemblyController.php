<?php

namespace App\Http\Controllers\Api;

use App\Enums\QuestionSource;
use App\Enums\QuestionStatus;
use App\Exceptions\BankGapException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Assessment\AssembleFormsRequest;
use App\Http\Resources\AssessmentFormResource;
use App\Models\Assessment;
use App\Models\Question;
use App\Services\Assessment\AssemblySeedResolver;
use App\Services\Assessment\DeterministicAssemblyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

class AssessmentAssemblyController extends Controller
{
    public function index(Assessment $assessment): JsonResponse
    {
        Gate::authorize('viewAny', Assessment::class);
        $forms = $assessment->forms()
            ->with([
                'deliveryScope',
                'assessment',
                // Frozen snapshot drives the preview; the question relation only
                // supplies immutable display metadata (topic name, source).
                'formQuestions.question:id,topic_id,source,type',
                'formQuestions.question.topic:id,name',
            ])
            ->orderByDesc('created_at')
            ->get();

        return $this->success(['items' => AssessmentFormResource::collection($forms)], 'Forms retrieved successfully');
    }

    public function assemble(
        AssembleFormsRequest $request,
        Assessment $assessment,
        DeterministicAssemblyService $service,
        AssemblySeedResolver $seedResolver
    ): JsonResponse {
        Gate::authorize('assemble', $assessment);

        // Phase S-1: seed is backend-owned. The normal Academic request omits
        // it entirely; the resolver reuses the persisted base seed for this
        // (assessment, delivery scope) if one already exists, or generates a
        // fresh one. An explicit seed (still accepted for backward
        // compatibility) always wins. DeterministicAssemblyService itself is
        // unchanged — it still just receives a plain positive int in
        // $options['seed'], exactly as before.
        $options = $request->validated();
        $options['seed'] = $seedResolver->resolve(
            $assessment,
            $options['audience_key'],
            isset($options['seed']) ? (int) $options['seed'] : null,
        );

        try {
            $result = $service->assemble($assessment, $request->user(), $options);
        } catch (BankGapException $exception) {
            return response()->json([
                'success' => false,
                'message' => 'Approved Question Bank cannot satisfy the blueprint.',
                'code' => 'bank_gap',
                'details' => $exception->details,
            ], 409);
        }

        // Additive: give the enriched resource the immutable display metadata it
        // needs without changing the assembler's own eager-loads. `$result['forms']`
        // may be a base Collection, so load per model rather than on the collection.
        $result['forms']->each(fn ($form) => $form->loadMissing([
            'deliveryScope', 'assessment', 'formQuestions.question.topic',
        ]));

        return $this->success([
            'forms' => AssessmentFormResource::collection($result['forms']),
            'checks' => $result['checks'],
            'created' => $result['created'],
            'repeatable' => $result['repeatable'],
        ], $result['created'] ? 'Equivalent forms assembled successfully' : 'Existing deterministic forms returned');
    }

    public function readiness(): JsonResponse
    {
        Gate::authorize('viewAny', Assessment::class);
        $rows = Question::query()
            ->where('status', QuestionStatus::APPROVED->value)
            ->with('topic:id,name')
            ->get()
            ->groupBy(fn (Question $question): string => implode('|', [
                $question->topic_id,
                (string) ($question->getRawOriginal('difficulty') ?: 'unknown'),
                (string) ($question->getRawOriginal('type') ?: 'unknown'),
            ]))
            ->map(function ($questions) {
                $question = $questions->first();

                return [
                    'topic_id' => $question->topic_id,
                    'topic_name' => $question->topic?->name,
                    'difficulty' => (string) ($question->getRawOriginal('difficulty') ?: 'unknown'),
                    'question_type' => (string) ($question->getRawOriginal('type') ?: 'unknown'),
                    'approved_count' => $questions->count(),
                ];
            })->values();

        // Backward compatible: `items` is byte-for-byte the same
        // APPROVED-only payload as before this addition. `pending_ai` is
        // purely additive, read-only visibility (Form Assembly
        // readiness/helper-text feature) — it must never be added to /
        // substituted for `approved_count`, and never influences which
        // questions DeterministicAssemblyService selects.
        return $this->success([
            'items' => $rows,
            'pending_ai' => $this->pendingAiReadiness(),
        ], 'Approved bank readiness retrieved successfully');
    }

    /**
     * Read-only visibility only: counts AI-generated questions that are
     * DRAFT (generated, not yet accepted by the generating
     * Instructor/Academic — see QuestionController::acceptGenerated()) or
     * IN_REVIEW (accepted, now awaiting governance via
     * QuestionReviewController::decide()), grouped by the exact same
     * (topic, difficulty, type) dimensions as the approved rows above so
     * the frontend can match a pending-AI cell to its corresponding
     * coverage gap. Deliberately excludes APPROVED (already counted
     * above), REJECTED, RETIRED and ARCHIVED — none of those are "on their
     * way" to filling a gap. Never affects assembly eligibility, which
     * remains exclusively APPROVED, unchanged, in DeterministicAssemblyService.
     *
     * @return Collection<int, array{topic_id: ?string, topic_name: ?string, difficulty: string, question_type: string, draft_count: int, in_review_count: int}>
     */
    private function pendingAiReadiness(): Collection
    {
        return Question::query()
            ->whereIn('source', [QuestionSource::AI->value, QuestionSource::AI_GENERATED->value])
            ->whereIn('status', [QuestionStatus::DRAFT->value, QuestionStatus::IN_REVIEW->value])
            ->with('topic:id,name')
            ->get()
            ->groupBy(fn (Question $question): string => implode('|', [
                $question->topic_id,
                (string) ($question->getRawOriginal('difficulty') ?: 'unknown'),
                (string) ($question->getRawOriginal('type') ?: 'unknown'),
            ]))
            ->map(function ($questions) {
                $question = $questions->first();

                return [
                    'topic_id' => $question->topic_id,
                    'topic_name' => $question->topic?->name,
                    'difficulty' => (string) ($question->getRawOriginal('difficulty') ?: 'unknown'),
                    'question_type' => (string) ($question->getRawOriginal('type') ?: 'unknown'),
                    'draft_count' => $questions->where('status', QuestionStatus::DRAFT)->count(),
                    'in_review_count' => $questions->where('status', QuestionStatus::IN_REVIEW)->count(),
                ];
            })->values();
    }
}
