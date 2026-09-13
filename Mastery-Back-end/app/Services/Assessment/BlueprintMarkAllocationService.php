<?php

namespace App\Services\Assessment;

use App\Exceptions\QuestionBankServiceException;
use App\Models\AssessmentBlueprint;
use App\Services\AI\QuestionBankClient;
use Illuminate\Support\Facades\Log;

/**
 * Marks-architecture fix (Option C — approved). Calls the AI's own,
 * unmodified allocate-marks algorithm (POST /api/question-bank/allocate-marks
 * via QuestionBankClient — never reimplemented here) ONCE per blueprint save,
 * using only the blueprint's own total_marks and its aggregate easy/medium/
 * hard counts across every topic row (no topic weighting — that concept was
 * deliberately removed from assessment_blueprint_rows and is not
 * resurrected here). The result is persisted onto the blueprint's own
 * `{easy,medium,hard}_mark_allocations` columns — never onto `questions`.
 *
 * Best-effort, exactly like every other AI integration in this codebase: if
 * the allocator is unreachable, or the blueprint has no marks/items to
 * allocate against, the blueprint is left with null allocation arrays and
 * DeterministicAssemblyService falls back to its pre-existing behaviour —
 * saving a blueprint never fails because of this.
 *
 * Never called during AI question generation (AiQuestionGenerationController)
 * — see that class's docblock for why that was the wrong moment.
 */
class BlueprintMarkAllocationService
{
    public function __construct(private readonly QuestionBankClient $client)
    {
    }

    public function allocate(AssessmentBlueprint $blueprint): void
    {
        $blueprint->loadMissing('rows');

        $totalMarks = (int) $blueprint->total_marks;
        $difficultyCounts = [
            'easy' => (int) $blueprint->rows->sum('easy_count'),
            'normal' => (int) $blueprint->rows->sum('medium_count'),
            'hard' => (int) $blueprint->rows->sum('hard_count'),
        ];

        if ($totalMarks <= 0 || array_sum($difficultyCounts) < 1) {
            $this->clear($blueprint);

            return;
        }

        try {
            $response = $this->client->allocateMarks($totalMarks, $difficultyCounts);
        } catch (QuestionBankServiceException $e) {
            Log::info('[QuestionBank] blueprint mark allocation unavailable; assembly will fall back to question default marks', [
                'blueprint_id' => $blueprint->id,
                'reason' => $e->reason,
            ]);
            $this->clear($blueprint);

            return;
        }

        $arrays = ['easy' => [], 'normal' => [], 'hard' => []];
        foreach ((array) ($response['allocations'] ?? []) as $allocation) {
            $difficulty = $allocation['difficulty'] ?? null;
            if (array_key_exists($difficulty, $arrays)) {
                $arrays[$difficulty][] = (int) ($allocation['mark'] ?? 0);
            }
        }

        $blueprint->update([
            'easy_mark_allocations' => $arrays['easy'],
            'medium_mark_allocations' => $arrays['normal'],
            'hard_mark_allocations' => $arrays['hard'],
        ]);
    }

    /**
     * Explicitly null (not empty arrays) so DeterministicAssemblyService's
     * `is_array(...)` presence check can tell "never allocated / allocator
     * unavailable" apart from "allocated, zero items in this difficulty" —
     * both are legitimate, but only the former should fall back per-slot.
     */
    private function clear(AssessmentBlueprint $blueprint): void
    {
        $blueprint->update([
            'easy_mark_allocations' => null,
            'medium_mark_allocations' => null,
            'hard_mark_allocations' => null,
        ]);
    }
}
