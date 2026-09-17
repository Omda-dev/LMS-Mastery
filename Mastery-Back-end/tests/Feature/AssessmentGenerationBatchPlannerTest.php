<?php

namespace Tests\Feature;

use App\Services\Assessment\AssessmentGenerationBatchPlanner;
use App\Services\Assessment\AssessmentGenerationGap;
use Tests\TestCase;

/**
 * Direct unit tests for AssessmentGenerationBatchPlanner::plan() — pure
 * sizing/allocation logic, no DB/HTTP. Regression coverage for the
 * generation-planner audit fix: batchSize used to be bounded by
 * min(topicDifficultyMissingTotal, typeMissingTotal), which collapsed to 0
 * — producing an empty, "unresolvable" plan — the instant EITHER dimension
 * was already fully covered while the other still had a genuine shortfall.
 * See GenerateAssessmentAiBatchJobTest for the end-to-end proof that the job
 * itself now calls the AI service in that exact scenario instead of failing
 * immediately with zero AI calls made.
 *
 * Every fixture below keeps sum(requested) equal across both dimensions —
 * the same invariant BlueprintInspector enforces on a real blueprint
 * (rowItems === typeItems) and that allocate()'s top-up pass relies on to
 * always be able to fully consume a batch's budget on whichever dimension
 * has the smaller missing total.
 */
class AssessmentGenerationBatchPlannerTest extends TestCase
{
    private function topicRow(string $difficulty, int $requested, int $approved, int $pendingAi, string $topicId = 'topic-1'): array
    {
        return [
            'topic_id' => $topicId,
            'topic_name' => 'Topic',
            'difficulty' => $difficulty,
            'requested' => $requested,
            'approved' => $approved,
            'pending_ai' => $pendingAi,
            'missing' => max(0, $requested - $approved - $pendingAi),
        ];
    }

    private function typeRow(string $type, int $requested, int $approved, int $pendingAi): array
    {
        return [
            'question_type' => $type,
            'requested' => $requested,
            'approved' => $approved,
            'pending_ai' => $pendingAi,
            'missing' => max(0, $requested - $approved - $pendingAi),
        ];
    }

    // 1. topic/difficulty fully covered, type short by 1 -> plan must NOT be empty (the exact screenshot shape).
    public function test_type_only_shortage_produces_a_non_empty_plan(): void
    {
        $gap = new AssessmentGenerationGap(
            [$this->topicRow('easy', requested: 5, approved: 5, pendingAi: 0)],
            [
                $this->typeRow('single_choice', requested: 4, approved: 5, pendingAi: 0),
                $this->typeRow('true_false', requested: 1, approved: 0, pendingAi: 0),
            ],
        );

        $plan = (new AssessmentGenerationBatchPlanner())->plan($gap, quotaRemaining: 5);

        $this->assertFalse($plan->isEmpty());
        $this->assertSame(1, $plan->batchSize);
        $this->assertSame(1, array_sum(array_column($plan->topicDifficultyAllocations, 'take')));
        $this->assertSame(1, array_sum(array_column($plan->typeAllocations, 'take')));
        $this->assertSame('true_false', $plan->typeAllocations[0]['question_type']);
    }

    // 2. type fully covered, topic/difficulty short by 1 -> plan must NOT be empty (mirror image of #1).
    public function test_topic_difficulty_only_shortage_produces_a_non_empty_plan(): void
    {
        $gap = new AssessmentGenerationGap(
            [
                $this->topicRow('easy', requested: 4, approved: 4, pendingAi: 0),
                $this->topicRow('medium', requested: 1, approved: 0, pendingAi: 0),
            ],
            [$this->typeRow('single_choice', requested: 5, approved: 5, pendingAi: 0)],
        );

        $plan = (new AssessmentGenerationBatchPlanner())->plan($gap, quotaRemaining: 5);

        $this->assertFalse($plan->isEmpty());
        $this->assertSame(1, $plan->batchSize);
        $this->assertSame(1, array_sum(array_column($plan->topicDifficultyAllocations, 'take')));
        $this->assertSame(1, array_sum(array_column($plan->typeAllocations, 'take')));
    }

    // 3. both dimensions missing, unequal totals -> bounded by deduplicated need, quota, and max batch.
    public function test_batch_size_bounded_by_deduplicated_need_quota_and_max_batch(): void
    {
        $gap = new AssessmentGenerationGap(
            [
                $this->topicRow('easy', requested: 3, approved: 0, pendingAi: 0),
                $this->topicRow('medium', requested: 2, approved: 2, pendingAi: 0),
            ],
            [
                $this->typeRow('single_choice', requested: 3, approved: 1, pendingAi: 0),
                $this->typeRow('true_false', requested: 2, approved: 2, pendingAi: 0),
            ],
        );
        // topicTotal (missing) = 3 + 0 = 3, typeTotal = 2 + 0 = 2 -> dedup need = max(3, 2) = 3.
        // sum(requested) = 5 on both sides, matching the real blueprint invariant.

        $plan = (new AssessmentGenerationBatchPlanner())->plan($gap, quotaRemaining: 10, maxPerBatch: 5);

        $this->assertSame(3, $plan->batchSize);
        $this->assertSame(3, array_sum(array_column($plan->topicDifficultyAllocations, 'take')));
        $this->assertSame(3, array_sum(array_column($plan->typeAllocations, 'take')));

        // Quota caps it further.
        $plan2 = (new AssessmentGenerationBatchPlanner())->plan($gap, quotaRemaining: 2, maxPerBatch: 5);
        $this->assertSame(2, $plan2->batchSize);

        // maxPerBatch caps it further.
        $plan3 = (new AssessmentGenerationBatchPlanner())->plan($gap, quotaRemaining: 10, maxPerBatch: 1);
        $this->assertSame(1, $plan3->batchSize);
    }

    // 4. both dimensions fully covered -> empty plan; generation must already have been treated as covered before planning (see GenerateAssessmentAiBatchJob::handle()'s isCovered() short-circuit).
    public function test_both_dimensions_covered_produces_an_empty_plan(): void
    {
        $gap = new AssessmentGenerationGap(
            [$this->topicRow('easy', requested: 5, approved: 5, pendingAi: 0)],
            [$this->typeRow('single_choice', requested: 5, approved: 5, pendingAi: 0)],
        );

        $plan = (new AssessmentGenerationBatchPlanner())->plan($gap, quotaRemaining: 5);

        $this->assertTrue($plan->isEmpty());
        $this->assertSame(0, $plan->batchSize);
        $this->assertSame([], $plan->topicDifficultyAllocations);
        $this->assertSame([], $plan->typeAllocations);
    }

    // 5. top-up allocation never exceeds a row's own requested ceiling, even split across multiple already-satisfied rows.
    public function test_top_up_allocation_never_exceeds_a_rows_own_requested_ceiling(): void
    {
        $gap = new AssessmentGenerationGap(
            [
                $this->topicRow('easy', requested: 2, approved: 2, pendingAi: 0),
                $this->topicRow('medium', requested: 2, approved: 2, pendingAi: 0),
            ],
            [$this->typeRow('open_response', requested: 4, approved: 0, pendingAi: 0)],
        );
        // topicTotal (missing) = 0 (both rows fully covered), typeTotal = 4 -> dedup need = 4.

        $plan = (new AssessmentGenerationBatchPlanner())->plan($gap, quotaRemaining: 10, maxPerBatch: 5);

        $this->assertSame(4, $plan->batchSize);
        $this->assertSame(4, array_sum(array_column($plan->topicDifficultyAllocations, 'take')));
        foreach ($plan->topicDifficultyAllocations as $allocation) {
            $this->assertLessThanOrEqual(
                $allocation['requested'],
                $allocation['take'],
                'top-up must never exceed a single row\'s own requested ceiling (no over-generation)'
            );
        }
    }
}
