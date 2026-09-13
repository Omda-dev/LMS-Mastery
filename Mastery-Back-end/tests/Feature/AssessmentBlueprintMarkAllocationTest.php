<?php

namespace Tests\Feature;

use App\Enums\RoleEnum;
use App\Models\Assessment;
use App\Models\AssessmentBlueprint;
use App\Models\Question;
use App\Models\Topic;
use App\Models\User;
use App\Services\Assessment\DeterministicAssemblyService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Marks-architecture fix, Option C (approved): exercises the REAL
 * blueprint-save -> AI allocate-marks -> DeterministicAssemblyService::assemble()
 * pipeline end to end — not manually-constructed AssessmentFormQuestion
 * fixtures (see AssessmentSpecificMarksTest for the grading-layer-only
 * proof that predates this fix). AI/QB is never called for real; every
 * allocate-marks response is faked at the HTTP boundary
 * (QuestionBankClient), and the allocation VALUES used here were traced by
 * hand against AI/QB's actual allocate_integer_marks() to stay realistic.
 */
class AssessmentBlueprintMarkAllocationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, RoleSeeder::class, RolePermissionSeeder::class]);
        // phpunit.xml disables question_bank by default (QUESTION_BANK_ENABLED=false)
        // — every test file that needs QuestionBankClient to actually call out
        // (faked below) re-enables it here, matching AiQuestionGenerationApiTest/
        // AllocateMarksApiTest/DirectQuestionGenerationApiTest's own setUp().
        config(['question_bank.enabled' => true, 'question_bank.base_url' => 'http://qb.test:8002']);
    }

    private function academicAdmin(): User
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value);

        return $user;
    }

    private function assessment(User $creator, string $title = 'Marks Assessment'): Assessment
    {
        return Assessment::create([
            'title' => $title.' '.uniqid(),
            'type' => 'course_exam',
            'form_count' => 1,
            'randomize_item_order' => false,
            'randomize_option_order' => false,
            'duration_minutes' => 45,
            'attempt_limit' => 1,
            'result_selection_rule' => 'highest',
            'result_release_mode' => 'manual',
            'created_by' => $creator->id,
            'is_graded' => true,
            'status' => 'draft',
        ]);
    }

    private function approvedQuestion(User $creator, Topic $topic, string $difficulty, string $content, float $defaultPoints = 1): Question
    {
        return Question::create([
            'created_by' => $creator->id,
            'topic_id' => $topic->id,
            'type' => 'single_choice',
            'difficulty' => $difficulty,
            'language' => 'en',
            'source' => 'human',
            'content' => $content,
            'options' => ['A', 'B'],
            'correct_answer' => ['correct' => 'A'],
            'default_points' => $defaultPoints,
            'mark' => $defaultPoints,
            'status' => 'approved',
        ]);
    }

    private function fakeAllocateMarks(array $allocations, int $totalMarks): void
    {
        Http::fake([
            '*/api/question-bank/allocate-marks' => Http::response([
                'total_marks' => $totalMarks,
                'total_questions' => count($allocations),
                'difficulty_counts' => [],
                'allocations' => $allocations,
                'summary' => [],
            ], 200),
        ]);
    }

    /**
     * Http::fake() keeps whichever matching stub was registered FIRST, not
     * the most recent one (later Http::fake() calls for the same URL
     * pattern are silently shadowed) — so a test that needs two different
     * allocate-marks responses in sequence (e.g. two different blueprint
     * saves) must register one request-aware callback instead of calling
     * fakeAllocateMarks() twice.
     */
    private function fakeAllocateMarksByTotal(array $responsesByTotalMarks): void
    {
        Http::fake([
            '*/api/question-bank/allocate-marks' => function ($request) use ($responsesByTotalMarks) {
                $totalMarks = (int) ($request->data()['total_marks'] ?? 0);
                $allocations = $responsesByTotalMarks[$totalMarks] ?? [];

                return Http::response([
                    'total_marks' => $totalMarks,
                    'total_questions' => count($allocations),
                    'difficulty_counts' => [],
                    'allocations' => $allocations,
                    'summary' => [],
                ], 200);
            },
        ]);
    }

    private function saveBlueprint(User $admin, Assessment $assessment, array $payload): \Illuminate\Testing\TestResponse
    {
        Sanctum::actingAs($admin, ['*']);

        return $this->putJson("/api/assessments/{$assessment->id}/blueprint", $payload);
    }

    // ==================== lifecycle: blueprint save persists to the blueprint, never the question ====================

    public function test_saving_a_blueprint_persists_the_ai_allocation_onto_the_blueprint_not_the_question(): void
    {
        $admin = $this->academicAdmin();
        $topic = Topic::create(['name' => 'Marks Topic '.uniqid()]);
        $question = $this->approvedQuestion($admin, $topic, 'easy', 'What is LLM?', 99);
        $assessment = $this->assessment($admin);

        $this->fakeAllocateMarks([['difficulty' => 'easy', 'mark' => 4]], 4);

        $this->saveBlueprint($admin, $assessment, [
            'total_marks' => 4,
            'rows' => [['topic_id' => $topic->id, 'easy_count' => 1, 'medium_count' => 0, 'hard_count' => 0]],
            'type_counts' => [['question_type' => 'single_choice', 'item_count' => 1]],
        ])->assertOk();

        $blueprint = AssessmentBlueprint::query()->where('assessment_id', $assessment->id)->firstOrFail();
        $this->assertSame([4], $blueprint->easy_mark_allocations);
        // Successfully allocated, simply zero items in these difficulties —
        // an empty array, not null (null is reserved for "never allocated /
        // allocator unreachable", asserted separately below).
        $this->assertSame([], $blueprint->medium_mark_allocations);
        $this->assertSame([], $blueprint->hard_mark_allocations);

        // The pre-existing question's own bank-wide mark is completely
        // untouched by saving a blueprint that happens to reference its topic.
        $this->assertSame(99.0, (float) $question->fresh()->default_points);
    }

    // ==================== A + B + C: the same QB question, real assembly, different assessments ====================

    /**
     * The exact product scenario, through the REAL pipeline: one Question
     * Bank question is assembled into Assessment A (total_marks=1) and,
     * separately, into Assessment B (total_marks=5) — both via
     * DeterministicAssemblyService::assemble(), the genuine production
     * assembly path, not a manually-constructed AssessmentFormQuestion.
     */
    public function test_the_same_qb_question_gets_different_real_assembled_marks_in_two_different_assessments(): void
    {
        $admin = $this->academicAdmin();
        $topic = Topic::create(['name' => 'Marks Topic '.uniqid()]);
        // ONE question, the only approved candidate for this topic/difficulty/
        // type — the search has no choice but to select it in both assemblies.
        $question = $this->approvedQuestion($admin, $topic, 'easy', 'What is LLM?', 99);

        $this->fakeAllocateMarksByTotal([
            1 => [['difficulty' => 'easy', 'mark' => 1]],
            5 => [['difficulty' => 'easy', 'mark' => 5]],
        ]);

        $assessmentA = $this->assessment($admin, 'Assessment A (1 total)');
        $this->saveBlueprint($admin, $assessmentA, [
            'total_marks' => 1,
            'rows' => [['topic_id' => $topic->id, 'easy_count' => 1, 'medium_count' => 0, 'hard_count' => 0]],
            'type_counts' => [['question_type' => 'single_choice', 'item_count' => 1]],
        ])->assertOk();

        $assessmentB = $this->assessment($admin, 'Assessment B (5 total)');
        $this->saveBlueprint($admin, $assessmentB, [
            'total_marks' => 5,
            'rows' => [['topic_id' => $topic->id, 'easy_count' => 1, 'medium_count' => 0, 'hard_count' => 0]],
            'type_counts' => [['question_type' => 'single_choice', 'item_count' => 1]],
        ])->assertOk();

        $service = app(DeterministicAssemblyService::class);
        $optionsA = ['audience_key' => 'a', 'form_count' => 1, 'seed' => 111];
        $optionsB = ['audience_key' => 'b', 'form_count' => 1, 'seed' => 222];

        $resultA = $service->assemble($assessmentA->fresh(), $admin, $optionsA);
        $resultB = $service->assemble($assessmentB->fresh(), $admin, $optionsB);

        $formQuestionA = $resultA['forms']->first()->formQuestions->first();
        $formQuestionB = $resultB['forms']->first()->formQuestions->first();

        $this->assertSame($question->id, $formQuestionA->question_id);
        $this->assertSame($question->id, $formQuestionB->question_id);
        $this->assertSame(1.0, (float) $formQuestionA->points, 'Assessment A must assemble the question at its own allocated mark.');
        $this->assertSame(5.0, (float) $formQuestionB->points, 'Assessment B must assemble the SAME question at its own, different allocated mark.');
        $this->assertSame(1.0, (float) $formQuestionA->question_snapshot['marks']);
        $this->assertSame(5.0, (float) $formQuestionB->question_snapshot['marks']);

        // The question's own bank-wide default (99) never leaked into either result.
        $this->assertSame(99.0, (float) $question->fresh()->default_points);
    }

    // ==================== D: editing the QB default mark after real assembly ====================

    public function test_editing_the_qb_default_mark_after_real_assembly_does_not_alter_the_historical_form(): void
    {
        $admin = $this->academicAdmin();
        $topic = Topic::create(['name' => 'Marks Topic '.uniqid()]);
        $question = $this->approvedQuestion($admin, $topic, 'easy', 'What is LLM?', 2);
        $assessment = $this->assessment($admin);

        $this->fakeAllocateMarks([['difficulty' => 'easy', 'mark' => 2]], 2);
        $this->saveBlueprint($admin, $assessment, [
            'total_marks' => 2,
            'rows' => [['topic_id' => $topic->id, 'easy_count' => 1, 'medium_count' => 0, 'hard_count' => 0]],
            'type_counts' => [['question_type' => 'single_choice', 'item_count' => 1]],
        ])->assertOk();

        $result = app(DeterministicAssemblyService::class)->assemble($assessment->fresh(), $admin, ['audience_key' => 'x', 'form_count' => 1, 'seed' => 1]);
        $formQuestion = $result['forms']->first()->formQuestions->first();
        $this->assertSame(2.0, (float) $formQuestion->points);

        // Instructor edits the QB question's own default/base mark afterward.
        $question->update(['default_points' => 50, 'mark' => 50]);

        $this->assertSame(2.0, (float) $formQuestion->fresh()->points, 'The already-assembled form must not change.');
    }

    // ==================== Allocation array integrity ====================

    public function test_allocation_arrays_sum_exactly_to_blueprint_total_marks_and_lengths_match_difficulty_counts(): void
    {
        $admin = $this->academicAdmin();
        $topic = Topic::create(['name' => 'Marks Topic '.uniqid()]);
        for ($i = 0; $i < 3; $i++) {
            $this->approvedQuestion($admin, $topic, 'hard', "Hard Q{$i}", 1);
        }
        $assessment = $this->assessment($admin);

        // A realistic, hand-traced allocate_integer_marks() output for
        // 3 hard questions summing to 8 (base 1 each + 5 remaining points
        // distributed round-robin to the running minimum): [3,3,2].
        $this->fakeAllocateMarks([
            ['difficulty' => 'hard', 'mark' => 3],
            ['difficulty' => 'hard', 'mark' => 3],
            ['difficulty' => 'hard', 'mark' => 2],
        ], 8);

        $this->saveBlueprint($admin, $assessment, [
            'total_marks' => 8,
            'rows' => [['topic_id' => $topic->id, 'easy_count' => 0, 'medium_count' => 0, 'hard_count' => 3]],
            'type_counts' => [['question_type' => 'single_choice', 'item_count' => 3]],
        ])->assertOk();

        $blueprint = AssessmentBlueprint::query()->where('assessment_id', $assessment->id)->firstOrFail();

        $this->assertSame([3, 3, 2], $blueprint->hard_mark_allocations, 'The exact ordered AI output must be preserved — not collapsed to a scalar.');
        $this->assertSame(8, array_sum($blueprint->hard_mark_allocations));
        $this->assertCount(3, $blueprint->hard_mark_allocations, 'Array length must match the row hard_count it was allocated for.');
    }

    /**
     * The decisive proof that assembly actually USES assigned_mark (not
     * just stores it): three approved "hard" questions each have their own
     * default_points = 1 (sum = 3). The blueprint's own allocation says
     * [3,3,2] (sum = 8). Under the OLD code (summing each candidate's own
     * default_points), no combination of these three points-1 questions
     * could EVER reach a target of 8 — assembly would throw a BankGapException.
     * Under the fixed code, assembly succeeds because the slot's assigned
     * mark — not the question's own mark — is what search() sums.
     */
    public function test_search_uses_the_blueprints_allocated_marks_even_when_they_disagree_with_each_questions_own_default_points(): void
    {
        $admin = $this->academicAdmin();
        $topic = Topic::create(['name' => 'Marks Topic '.uniqid()]);
        $questionIds = [];
        for ($i = 0; $i < 3; $i++) {
            $questionIds[] = $this->approvedQuestion($admin, $topic, 'hard', "Hard Q{$i}", 1)->id;
        }
        $assessment = $this->assessment($admin);

        $this->fakeAllocateMarks([
            ['difficulty' => 'hard', 'mark' => 3],
            ['difficulty' => 'hard', 'mark' => 3],
            ['difficulty' => 'hard', 'mark' => 2],
        ], 8);
        $this->saveBlueprint($admin, $assessment, [
            'total_marks' => 8,
            'rows' => [['topic_id' => $topic->id, 'easy_count' => 0, 'medium_count' => 0, 'hard_count' => 3]],
            'type_counts' => [['question_type' => 'single_choice', 'item_count' => 3]],
        ])->assertOk();

        $result = app(DeterministicAssemblyService::class)->assemble($assessment->fresh(), $admin, ['audience_key' => 'x', 'form_count' => 1, 'seed' => 1]);

        $form = $result['forms']->first();
        $this->assertCount(3, $form->formQuestions);
        $this->assertSame(8.0, (float) $form->formQuestions->sum('points'), 'Total must equal the blueprint allocation sum (8), not the questions\' own default sum (3).');
        $this->assertEqualsCanonicalizing([3.0, 3.0, 2.0], $form->formQuestions->pluck('points')->map(fn ($p) => (float) $p)->all());
        $this->assertEqualsCanonicalizing($questionIds, $form->formQuestions->pluck('question_id')->all());
    }

    // ==================== Legacy fallback ====================

    /**
     * A blueprint created WITHOUT ever going through the save endpoint (no
     * allocation arrays at all — the exact shape of every blueprint that
     * existed before this feature) must assemble EXACTLY as it always has:
     * points = the question's own default_points/mark.
     */
    public function test_legacy_blueprint_with_no_allocation_arrays_falls_back_to_question_default_points(): void
    {
        $admin = $this->academicAdmin();
        $topic = Topic::create(['name' => 'Marks Topic '.uniqid()]);
        $question = $this->approvedQuestion($admin, $topic, 'medium', 'Legacy question', 7);
        $assessment = $this->assessment($admin);

        // Built directly, bypassing AssessmentBlueprintController entirely —
        // no allocate-marks call ever happens, matching every pre-existing
        // blueprint in production today.
        $blueprint = $assessment->blueprint()->create(['total_marks' => 7]);
        $blueprint->rows()->create(['topic_id' => $topic->id, 'easy_count' => 0, 'medium_count' => 1, 'hard_count' => 0]);
        $blueprint->typeCounts()->create(['question_type' => 'single_choice', 'item_count' => 1]);

        $this->assertNull($blueprint->fresh()->easy_mark_allocations);
        $this->assertNull($blueprint->fresh()->medium_mark_allocations);
        $this->assertNull($blueprint->fresh()->hard_mark_allocations);

        $result = app(DeterministicAssemblyService::class)->assemble($assessment->fresh(), $admin, ['audience_key' => 'legacy', 'form_count' => 1, 'seed' => 1]);

        $formQuestion = $result['forms']->first()->formQuestions->first();
        $this->assertSame($question->id, $formQuestion->question_id);
        $this->assertSame(7.0, (float) $formQuestion->points, 'With no allocation, points must equal the question\'s own default_points exactly as before this fix.');
    }
}
