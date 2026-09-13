<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\QuestionBankServiceException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Question\AllocateMarksRequest;
use App\Models\Question;
use App\Services\AI\QuestionBankClient;
use App\Services\AI\QuestionBankGenerationRequestBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/**
 * POST /api/questions/allocate-marks
 *
 * Integration-audit Step 6: a thin proxy to the AI Question Bank's own
 * deterministic mark-allocation algorithm (POST /api/question-bank/allocate-marks
 * — AI/QB app/api/question_bank.py's allocate_marks_endpoint(), backed by
 * allocate_integer_marks()). Laravel never reimplements that algorithm; this
 * controller only validates shape, translates medium<->normal, and normalizes
 * the response back into Laravel's own vocabulary.
 *
 * Distinct from DeterministicAssemblyService: that service SELECTS already-
 * authored, already-marked approved questions to hit an assessment form's
 * exact total_marks. This endpoint instead proposes NEW per-question mark
 * values (grouped by difficulty) for questions not yet created/imported —
 * e.g. before or during AI generation, or when hand-authoring a batch. It is
 * never called by, and never modifies, DeterministicAssemblyService.
 *
 * Same authorization population as direct AI generation (Instructor /
 * Academic Administrator via QuestionPolicy::create) — allocating marks for
 * not-yet-existing questions is part of the same authoring capability.
 */
class AllocateMarksController extends Controller
{
    public function __construct(
        private readonly QuestionBankClient $client,
    ) {
    }

    public function allocate(AllocateMarksRequest $request): JsonResponse
    {
        Gate::authorize('create', Question::class);

        $counts = (array) $request->validated('difficulty_counts');
        $aiDifficultyCounts = [
            'easy' => (int) ($counts['easy'] ?? 0),
            'normal' => (int) ($counts['medium'] ?? 0),
            'hard' => (int) ($counts['hard'] ?? 0),
        ];

        try {
            $body = $this->client->allocateMarks((int) $request->validated('total_marks'), $aiDifficultyCounts);
        } catch (QuestionBankServiceException $e) {
            return $this->error($e->getMessage(), $e->status, ['reason' => $e->reason]);
        }

        return $this->success($this->normalize($body), 'Marks allocated successfully');
    }

    /**
     * Translates the AI response back into Laravel's own difficulty
     * vocabulary (easy/medium/hard) — the frontend never sees "normal".
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function normalize(array $body): array
    {
        $toLaravel = fn (string $aiDifficulty) => array_search(
            $aiDifficulty,
            QuestionBankGenerationRequestBuilder::DIFFICULTY_MAP,
            true
        ) ?: $aiDifficulty;

        $difficultyCounts = (array) ($body['difficulty_counts'] ?? []);
        $summary = (array) ($body['summary'] ?? []);
        $allocations = array_map(
            fn (array $item) => [
                'difficulty' => $toLaravel((string) ($item['difficulty'] ?? '')),
                'mark' => (int) ($item['mark'] ?? 0),
            ],
            (array) ($body['allocations'] ?? [])
        );

        return [
            'total_marks' => (int) ($body['total_marks'] ?? 0),
            'total_questions' => (int) ($body['total_questions'] ?? 0),
            'difficulty_counts' => [
                'easy' => (int) ($difficultyCounts['easy'] ?? 0),
                'medium' => (int) ($difficultyCounts['normal'] ?? 0),
                'hard' => (int) ($difficultyCounts['hard'] ?? 0),
            ],
            'allocations' => $allocations,
            'summary' => [
                'easy' => $summary['easy'] ?? null,
                'medium' => $summary['normal'] ?? null,
                'hard' => $summary['hard'] ?? null,
            ],
        ];
    }
}
