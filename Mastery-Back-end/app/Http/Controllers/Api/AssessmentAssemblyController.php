<?php

namespace App\Http\Controllers\Api;

use App\Enums\QuestionStatus;
use App\Exceptions\BankGapException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Assessment\AssembleFormsRequest;
use App\Http\Resources\AssessmentFormResource;
use App\Models\Assessment;
use App\Models\Question;
use App\Services\Assessment\DeterministicAssemblyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

class AssessmentAssemblyController extends Controller
{
    public function index(Assessment $assessment): JsonResponse
    {
        Gate::authorize('viewAny', Assessment::class);
        $forms = $assessment->forms()->with(['deliveryScope', 'formQuestions'])->orderByDesc('created_at')->get();

        return $this->success(['items' => AssessmentFormResource::collection($forms)], 'Forms retrieved successfully');
    }

    public function assemble(
        AssembleFormsRequest $request,
        Assessment $assessment,
        DeterministicAssemblyService $service
    ): JsonResponse {
        Gate::authorize('assemble', $assessment);

        try {
            $result = $service->assemble($assessment, $request->user(), $request->validated());
        } catch (BankGapException $exception) {
            return response()->json([
                'success' => false,
                'message' => 'Approved Question Bank cannot satisfy the blueprint.',
                'code' => 'bank_gap',
                'details' => $exception->details,
            ], 409);
        }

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
