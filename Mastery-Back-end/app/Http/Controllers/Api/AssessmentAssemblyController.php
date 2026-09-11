<?php

namespace App\Http\Controllers\Api;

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

        return $this->success(['items' => $rows], 'Approved bank readiness retrieved successfully');
    }
}
