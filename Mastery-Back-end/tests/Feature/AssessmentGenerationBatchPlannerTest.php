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

    // --- planFromCoverage Tests ---

    // A. Exact joint gap
    public function test_plan_from_coverage_generates_only_exact_missing_joint_requirements(): void
    {
        // Scenario: Blueprint requires:
        // Easy Single Choice = 2, Easy Short Answer = 2, Hard Open Response = 1
        // Bank has: 2 Easy SC, 1 Easy SA, 1 Hard OR
        // Coverage gaps reports only: Easy Short Answer = 1
        $coverage = [
            'is_covered' => false,
            'gaps' => [
                [
                    'topic_id' => 'topic-1',
                    'topic_name' => 'Generative AI',
                    'difficulty' => 'easy',
                    'question_type' => 'short_answer',
                    'requested' => 2,
                    'available' => 1,
                    'missing' => 1,
                    'reason' => 'missing_combination',
                ],
            ],
            'conflicts' => [],
        ];

        $planner = new AssessmentGenerationBatchPlanner();
        $plan = $planner->planFromCoverage($coverage, quotaRemaining: 10, maxPerBatch: 5);

        $this->assertFalse($plan->isEmpty());
        $this->assertSame(1, $plan->batchSize);

        // Assert topicDifficultyAllocations contains ONLY easy = 1 for topic-1
        $this->assertCount(1, $plan->topicDifficultyAllocations);
        $this->assertSame('topic-1', $plan->topicDifficultyAllocations[0]['topic_id']);
        $this->assertSame('easy', $plan->topicDifficultyAllocations[0]['difficulty']);
        $this->assertSame(1, $plan->topicDifficultyAllocations[0]['take']);

        // Assert typeAllocations contains ONLY short_answer = 1
        $this->assertCount(1, $plan->typeAllocations);
        $this->assertSame('short_answer', $plan->typeAllocations[0]['question_type']);
        $this->assertSame(1, $plan->typeAllocations[0]['take']);

        // Assert zero unrelated types or difficulties
        $allocatedTypes = array_column($plan->typeAllocations, 'question_type');
        $this->assertNotContains('single_choice', $allocatedTypes);
        $this->assertNotContains('open_response', $allocatedTypes);

        $allocatedDiffs = array_column($plan->topicDifficultyAllocations, 'difficulty');
        $this->assertNotContains('hard', $allocatedDiffs);
        $this->assertNotContains('medium', $allocatedDiffs);

        // Joint allocations property
        $this->assertCount(1, $plan->jointAllocations);
        $this->assertSame('short_answer', $plan->jointAllocations[0]['question_type']);
        $this->assertSame('easy', $plan->jointAllocations[0]['difficulty']);
        $this->assertSame('topic-1', $plan->jointAllocations[0]['topic_id']);
        $this->assertSame(1, $plan->jointAllocations[0]['take']);
    }

    // B. Multiple joint gaps preserve pairing
    public function test_plan_from_coverage_preserves_multiple_joint_gap_pairings(): void
    {
        // Gap 1: Topic A / easy / short_answer / missing 2
        // Gap 2: Topic B / hard / single_choice / missing 1
        $coverage = [
            'is_covered' => false,
            'gaps' => [
                [
                    'topic_id' => 'topic-A',
                    'topic_name' => 'Topic A',
                    'difficulty' => 'easy',
                    'question_type' => 'short_answer',
                    'requested' => 2,
                    'available' => 0,
                    'missing' => 2,
                ],
                [
                    'topic_id' => 'topic-B',
                    'topic_name' => 'Topic B',
                    'difficulty' => 'hard',
                    'question_type' => 'single_choice',
                    'requested' => 1,
                    'available' => 0,
                    'missing' => 1,
                ],
            ],
            'conflicts' => [],
        ];

        $planner = new AssessmentGenerationBatchPlanner();
        $plan = $planner->planFromCoverage($coverage, quotaRemaining: 10, maxPerBatch: 5);

        $this->assertSame(3, $plan->batchSize);
        $this->assertSame(3, array_sum(array_column($plan->topicDifficultyAllocations, 'take')));
        $this->assertSame(3, array_sum(array_column($plan->typeAllocations, 'take')));

        // Topic A -> easy 2
        $topicA = collect($plan->topicDifficultyAllocations)->firstWhere('topic_id', 'topic-A');
        $this->assertNotNull($topicA);
        $this->assertSame('easy', $topicA['difficulty']);
        $this->assertSame(2, $topicA['take']);

        // Topic B -> hard 1
        $topicB = collect($plan->topicDifficultyAllocations)->firstWhere('topic_id', 'topic-B');
        $this->assertNotNull($topicB);
        $this->assertSame('hard', $topicB['difficulty']);
        $this->assertSame(1, $topicB['take']);

        // Types: short_answer 2, single_choice 1
        $typeSA = collect($plan->typeAllocations)->firstWhere('question_type', 'short_answer');
        $this->assertNotNull($typeSA);
        $this->assertSame(2, $typeSA['take']);

        $typeSC = collect($plan->typeAllocations)->firstWhere('question_type', 'single_choice');
        $this->assertNotNull($typeSC);
        $this->assertSame(1, $typeSC['take']);

        // Joint allocations verification
        $this->assertCount(2, $plan->jointAllocations);
        $this->assertSame('topic-A', $plan->jointAllocations[0]['topic_id']);
        $this->assertSame('easy', $plan->jointAllocations[0]['difficulty']);
        $this->assertSame('short_answer', $plan->jointAllocations[0]['question_type']);
        $this->assertSame(2, $plan->jointAllocations[0]['take']);

        $this->assertSame('topic-B', $plan->jointAllocations[1]['topic_id']);
        $this->assertSame('hard', $plan->jointAllocations[1]['difficulty']);
        $this->assertSame('single_choice', $plan->jointAllocations[1]['question_type']);
        $this->assertSame(1, $plan->jointAllocations[1]['take']);
    }

    // C. Batch limit: total missing > maxPerBatch respects maxPerBatch and quota
    public function test_plan_from_coverage_respects_max_batch_size_and_quota(): void
    {
        $coverage = [
            'is_covered' => false,
            'gaps' => [
                [
                    'topic_id' => 'topic-1',
                    'difficulty' => 'easy',
                    'question_type' => 'short_answer',
                    'missing' => 8,
                ],
            ],
            'conflicts' => [],
        ];

        $planner = new AssessmentGenerationBatchPlanner();

        // Capped by maxPerBatch = 5
        $plan = $planner->planFromCoverage($coverage, quotaRemaining: 10, maxPerBatch: 5);
        $this->assertSame(5, $plan->batchSize);
        $this->assertSame(5, $plan->topicDifficultyAllocations[0]['take']);
        $this->assertSame(5, $plan->typeAllocations[0]['take']);

        // Capped by quotaRemaining = 3
        $plan2 = $planner->planFromCoverage($coverage, quotaRemaining: 3, maxPerBatch: 5);
        $this->assertSame(3, $plan2->batchSize);
        $this->assertSame(3, $plan2->topicDifficultyAllocations[0]['take']);
        $this->assertSame(3, $plan2->typeAllocations[0]['take']);
    }

    // D. Zero/empty gaps produces an empty plan
    public function test_plan_from_coverage_returns_empty_plan_when_gaps_are_empty(): void
    {
        $coverage = [
            'is_covered' => true,
            'gaps' => [],
            'conflicts' => [],
        ];

        $planner = new AssessmentGenerationBatchPlanner();
        $plan = $planner->planFromCoverage($coverage, quotaRemaining: 10);

        $this->assertTrue($plan->isEmpty());
        $this->assertSame(0, $plan->batchSize);
        $this->assertSame([], $plan->topicDifficultyAllocations);
        $this->assertSame([], $plan->typeAllocations);
        $this->assertSame([], $plan->jointAllocations);

        // Also when gaps have missing <= 0
        $coverageWithZeroMissing = [
            'is_covered' => true,
            'gaps' => [
                ['topic_id' => 'topic-1', 'difficulty' => 'easy', 'question_type' => 'short_answer', 'missing' => 0],
            ],
            'conflicts' => [],
        ];
        $plan2 = $planner->planFromCoverage($coverageWithZeroMissing, quotaRemaining: 10);
        $this->assertTrue($plan2->isEmpty());
    }

    // E. Conflicts without usable affected_slots data (e.g. older/malformed
    // shape) are not actionable — a conflict this method cannot resolve to
    // any real (topic_id, difficulty) candidate must never produce a
    // phantom non-empty plan.
    public function test_plan_from_coverage_does_not_invent_request_when_conflicts_have_no_affected_slots(): void
    {
        $coverage = [
            'is_covered' => false,
            'gaps' => [],
            'conflicts' => [
                [
                    'reason' => 'global_type_distribution',
                    'question_type' => 'code',
                    'missing' => 2,
                    'affected_topics' => ['Topic A', 'Topic B'],
                    'message' => "Question type 'code' has an unmet quota of 2 item(s)",
                ],
            ],
        ];

        $planner = new AssessmentGenerationBatchPlanner();
        $plan = $planner->planFromCoverage($coverage, quotaRemaining: 10);

        $this->assertTrue($plan->isEmpty());
        $this->assertSame(0, $plan->batchSize);
        $this->assertSame([], $plan->topicDifficultyAllocations);
        $this->assertSame([], $plan->typeAllocations);
        $this->assertSame([], $plan->jointAllocations);
    }

    // F. Bug fix regression: a conflict WITH affected_slots (the shape
    // AssessmentCoverageService now always includes) must produce a real,
    // non-empty, well-formed plan instead of failing the whole task with 0
    // questions generated. This is the exact shape the real failing
    // assessment produced: two single-topic conflicts (open_response and
    // code, each missing 1 in the same topic/difficulty candidate) that
    // AssessmentGenerationGapService's own independent-dimension totals
    // reported as fully covered (0 missing) while the joint Max-Flow
    // coverage correctly found otherwise.
    public function test_plan_from_coverage_uses_affected_slots_to_resolve_a_conflict(): void
    {
        $coverage = [
            'is_covered' => false,
            'gaps' => [],
            'conflicts' => [
                [
                    'reason' => 'global_type_distribution',
                    'question_type' => 'open_response',
                    'available' => 0,
                    'missing' => 1,
                    'affected_topics' => ['Module 1'],
                    'affected_slots' => [
                        ['topic_id' => 'topic-1', 'topic_name' => 'Module 1', 'difficulty' => 'easy', 'missing' => 1],
                    ],
                    'message' => "Question type 'open_response' has an unmet quota of 1 item(s) across candidate topics.",
                ],
                [
                    'reason' => 'global_type_distribution',
                    'question_type' => 'code',
                    'available' => 0,
                    'missing' => 1,
                    'affected_topics' => ['Module 1'],
                    'affected_slots' => [
                        ['topic_id' => 'topic-1', 'topic_name' => 'Module 1', 'difficulty' => 'easy', 'missing' => 1],
                    ],
                    'message' => "Question type 'code' has an unmet quota of 1 item(s) across candidate topics.",
                ],
            ],
        ];

        $planner = new AssessmentGenerationBatchPlanner();
        $plan = $planner->planFromCoverage($coverage, quotaRemaining: 10, maxPerBatch: 5);

        $this->assertFalse($plan->isEmpty());
        $this->assertSame(2, $plan->batchSize);

        // The AI request contract invariant: both dimensions must sum equally.
        $this->assertSame(
            array_sum(array_column($plan->topicDifficultyAllocations, 'take')),
            array_sum(array_column($plan->typeAllocations, 'take')),
        );
        $this->assertSame(2, array_sum(array_column($plan->typeAllocations, 'take')));

        $types = array_column($plan->typeAllocations, 'question_type');
        $this->assertContains('open_response', $types);
        $this->assertContains('code', $types);

        // Every topic/difficulty allocation must come from the conflict's
        // OWN declared candidate slot — never an invented one.
        foreach ($plan->topicDifficultyAllocations as $allocation) {
            $this->assertSame('topic-1', $allocation['topic_id']);
            $this->assertSame('easy', $allocation['difficulty']);
        }
    }

    // G. A conflict with MULTIPLE candidate slots spreads its missing count
    // across them (round-robin) instead of dumping it all on the first
    // candidate — since a "conflict" specifically means no single slot is
    // definitively the right one.
    public function test_plan_from_coverage_spreads_a_conflict_across_multiple_candidate_slots(): void
    {
        $coverage = [
            'is_covered' => false,
            'gaps' => [],
            'conflicts' => [
                [
                    'reason' => 'global_type_distribution',
                    'question_type' => 'code',
                    'available' => 0,
                    'missing' => 2,
                    'affected_topics' => ['Topic A', 'Topic B'],
                    'affected_slots' => [
                        ['topic_id' => 'topic-A', 'topic_name' => 'Topic A', 'difficulty' => 'easy', 'missing' => 1],
                        ['topic_id' => 'topic-B', 'topic_name' => 'Topic B', 'difficulty' => 'medium', 'missing' => 1],
                    ],
                    'message' => "Question type 'code' has an unmet quota of 2 item(s) across candidate topics.",
                ],
            ],
        ];

        $planner = new AssessmentGenerationBatchPlanner();
        $plan = $planner->planFromCoverage($coverage, quotaRemaining: 10, maxPerBatch: 5);

        $this->assertFalse($plan->isEmpty());
        $this->assertSame(2, $plan->batchSize);
        $this->assertCount(2, $plan->topicDifficultyAllocations);

        $topicA = collect($plan->topicDifficultyAllocations)->firstWhere('topic_id', 'topic-A');
        $topicB = collect($plan->topicDifficultyAllocations)->firstWhere('topic_id', 'topic-B');
        $this->assertSame(1, $topicA['take']);
        $this->assertSame(1, $topicB['take']);
        $this->assertSame(
            array_sum(array_column($plan->topicDifficultyAllocations, 'take')),
            array_sum(array_column($plan->typeAllocations, 'take')),
        );
    }

    // H. Bug fix regression (real assessment "0201" / Module 1 - Full Stack):
    // SIX different question types each independently in conflict with
    // missing=1, all sharing the SAME two candidate slots [medium, hard],
    // medium declared capacity 4, hard declared capacity 2 — exactly the
    // shape that broke in production. The old implementation restarted its
    // round-robin index at 0 for every conflict/type, so `missing=1` meant
    // index 0 (medium) was picked every single time and hard NEVER received
    // an allocation, even though it had its own declared capacity. The fix
    // must fill medium up to its own capacity (4) before spilling into hard,
    // landing on exactly 4 medium + 2 hard — never more than either slot's
    // own declared capacity, and never dropping the hard allocation.
    public function test_plan_from_coverage_respects_each_slots_own_capacity_across_multiple_single_unit_conflicts(): void
    {
        $affectedSlots = [
            ['topic_id' => 'topic-1', 'topic_name' => 'Module 1 - Full Stack', 'difficulty' => 'medium', 'missing' => 4],
            ['topic_id' => 'topic-1', 'topic_name' => 'Module 1 - Full Stack', 'difficulty' => 'hard', 'missing' => 2],
        ];

        $types = ['multiple_response', 'true_false', 'short_answer', 'open_response', 'numeric', 'code'];
        $conflicts = array_map(fn ($type) => [
            'reason' => 'global_type_distribution',
            'question_type' => $type,
            'available' => 0,
            'missing' => 1,
            'affected_topics' => ['Module 1 - Full Stack'],
            'affected_slots' => $affectedSlots,
            'message' => "Question type '{$type}' has an unmet quota of 1 item(s) across candidate topics.",
        ], $types);

        $coverage = ['is_covered' => false, 'gaps' => [], 'conflicts' => $conflicts];

        $planner = new AssessmentGenerationBatchPlanner();
        $plan = $planner->planFromCoverage($coverage, quotaRemaining: 10, maxPerBatch: 10);

        $this->assertFalse($plan->isEmpty());
        $this->assertSame(6, $plan->batchSize);

        $medium = collect($plan->topicDifficultyAllocations)->firstWhere('difficulty', 'medium');
        $hard = collect($plan->topicDifficultyAllocations)->firstWhere('difficulty', 'hard');

        $this->assertNotNull($medium, 'medium must receive an allocation');
        $this->assertNotNull($hard, 'hard must NOT be starved by the per-conflict index reset bug');
        $this->assertSame(4, $medium['take']);
        $this->assertSame(2, $hard['take']);

        // No slot may ever exceed its own declared capacity.
        $this->assertLessThanOrEqual(4, $medium['take']);
        $this->assertLessThanOrEqual(2, $hard['take']);

        // Every type still contributes exactly 1, and the two dimensions
        // still sum to the same total — the AI request contract invariant.
        $this->assertSame(6, array_sum(array_column($plan->typeAllocations, 'take')));
        $this->assertSame(
            array_sum(array_column($plan->topicDifficultyAllocations, 'take')),
            array_sum(array_column($plan->typeAllocations, 'take')),
        );
        foreach ($plan->typeAllocations as $allocation) {
            $this->assertSame(1, $allocation['take']);
        }
    }
}
