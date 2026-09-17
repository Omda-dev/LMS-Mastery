<?php

namespace Tests\Feature;

use App\Models\AcademicNode;
use App\Models\Assessment;
use App\Models\AssessmentBlueprint;
use App\Models\Question;
use App\Models\Topic;
use App\Models\User;
use App\Services\Assessment\AssessmentGenerationGapService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * AssessmentGenerationGapService — "how many more questions does AI still
 * need to generate", NOT assembly readiness (domain/assessmentCoverage.js
 * stays approved-only, unchanged). The critical behavior under test: a
 * DRAFT/IN_REVIEW AI-generated question already counts as covered here,
 * even though it does not count toward approved assembly coverage.
 */
class AssessmentGenerationGapServiceTest extends TestCase
{
    use RefreshDatabase;

    private AcademicNode $diploma;

    private Topic $topicA;

    private Topic $topicB;

    private User $creator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->diploma = AcademicNode::query()->create(['level' => 'diploma', 'title' => 'AI', 'status' => 'active']);
        $this->topicA = Topic::query()->create(['name' => 'Topic A', 'diploma_node_id' => $this->diploma->id, 'kind' => 'topic', 'status' => 'active', 'display_order' => 1]);
        $this->topicB = Topic::query()->create(['name' => 'Topic B', 'diploma_node_id' => $this->diploma->id, 'kind' => 'topic', 'status' => 'active', 'display_order' => 2]);
        $this->creator = User::factory()->create();
    }

    private function assessmentWith(array $rows, array $typeCounts): Assessment
    {
        $assessment = Assessment::query()->create([
            'title' => 'Gap Test', 'type' => 'course_exam', 'form_count' => 1,
            'randomize_item_order' => true, 'randomize_option_order' => true,
            'duration_minutes' => 60, 'attempt_limit' => 1,
            'result_selection_rule' => 'highest', 'result_release_mode' => 'manual',
            'created_by' => $this->creator->id, 'is_graded' => true, 'status' => 'draft',
        ]);
        $blueprint = AssessmentBlueprint::query()->create(['assessment_id' => $assessment->id, 'total_marks' => 20]);
        foreach ($rows as $row) {
            $blueprint->rows()->create($row);
        }
        foreach ($typeCounts as $type => $count) {
            $blueprint->typeCounts()->create(['question_type' => $type, 'item_count' => $count]);
        }

        return $assessment;
    }

    private function singleTopicAssessment(int $easy = 5, string $type = 'single_choice', int $typeCount = 5): Assessment
    {
        return $this->assessmentWith(
            [['topic_id' => $this->topicA->id, 'easy_count' => $easy, 'medium_count' => 0, 'hard_count' => 0, 'session_ids' => []]],
            [$type => $typeCount],
        );
    }

    private function makeQuestion(array $overrides = []): Question
    {
        return Question::create(array_merge([
            'created_by' => $this->creator->id,
            'topic_id' => $this->topicA->id,
            'type' => 'single_choice',
            'difficulty' => 'easy',
            'language' => 'en',
            'source' => 'human',
            'content' => 'Q',
            'options' => ['A', 'B'],
            'correct_answer' => ['correct' => 'A'],
            'mark' => 1,
            'default_points' => 1,
            'status' => 'approved',
        ], $overrides));
    }

    private function gapService(): AssessmentGenerationGapService
    {
        return app(AssessmentGenerationGapService::class);
    }

    // 1. requested 5 / approved 0 / pending 0 -> gap 5
    public function test_no_coverage_at_all_gives_the_full_gap(): void
    {
        $assessment = $this->singleTopicAssessment();

        $gap = $this->gapService()->compute($assessment);

        $this->assertSame(5, $gap->topicDifficultyGaps[0]['missing']);
        $this->assertSame(5, $gap->typeGaps[0]['missing']);
        $this->assertFalse($gap->isCovered());
    }

    // 2. requested 5 / approved 2 -> gap 3
    public function test_approved_questions_reduce_the_gap(): void
    {
        $assessment = $this->singleTopicAssessment();
        $this->makeQuestion(['status' => 'approved']);
        $this->makeQuestion(['status' => 'approved']);

        $gap = $this->gapService()->compute($assessment);

        $this->assertSame(3, $gap->topicDifficultyGaps[0]['missing']);
        $this->assertSame(3, $gap->typeGaps[0]['missing']);
    }

    // 3. requested 5 / pending draft 2 -> gap 3
    public function test_pending_ai_draft_questions_reduce_the_gap(): void
    {
        $assessment = $this->singleTopicAssessment();
        $this->makeQuestion(['status' => 'draft', 'source' => 'ai']);
        $this->makeQuestion(['status' => 'draft', 'source' => 'ai']);

        $gap = $this->gapService()->compute($assessment);

        $this->assertSame(3, $gap->topicDifficultyGaps[0]['missing']);
        $this->assertSame(3, $gap->typeGaps[0]['missing']);
    }

    // 4. requested 5 / in_review AI 2 -> gap 3
    public function test_pending_ai_in_review_questions_reduce_the_gap(): void
    {
        $assessment = $this->singleTopicAssessment();
        $this->makeQuestion(['status' => 'in_review', 'source' => 'ai']);
        $this->makeQuestion(['status' => 'in_review', 'source' => 'ai_generated']);

        $gap = $this->gapService()->compute($assessment);

        $this->assertSame(3, $gap->topicDifficultyGaps[0]['missing']);
    }

    // 5. requested 5 / approved 2 / pending 2 -> gap 1
    public function test_approved_and_pending_ai_combine(): void
    {
        $assessment = $this->singleTopicAssessment();
        $this->makeQuestion(['status' => 'approved']);
        $this->makeQuestion(['status' => 'approved']);
        $this->makeQuestion(['status' => 'draft', 'source' => 'ai']);
        $this->makeQuestion(['status' => 'in_review', 'source' => 'ai']);

        $gap = $this->gapService()->compute($assessment);

        $this->assertSame(1, $gap->topicDifficultyGaps[0]['missing']);
        $this->assertFalse($gap->isCovered());
    }

    // 6. rejected AI does NOT reduce generation gap
    public function test_rejected_ai_question_does_not_reduce_the_gap(): void
    {
        $assessment = $this->singleTopicAssessment();
        $this->makeQuestion(['status' => 'rejected', 'source' => 'ai']);
        $this->makeQuestion(['status' => 'retired', 'source' => 'ai']);
        $this->makeQuestion(['status' => 'archived', 'source' => 'ai']);

        $gap = $this->gapService()->compute($assessment);

        $this->assertSame(5, $gap->topicDifficultyGaps[0]['missing']);
    }

    // 7. unrelated topic questions do NOT reduce gap
    public function test_questions_from_an_unrelated_topic_do_not_reduce_the_gap(): void
    {
        $assessment = $this->singleTopicAssessment();
        $this->makeQuestion(['topic_id' => $this->topicB->id, 'status' => 'approved']);

        $gap = $this->gapService()->compute($assessment);

        $this->assertSame(5, $gap->topicDifficultyGaps[0]['missing']);
    }

    // 8. manual/approved bank questions reduce gap appropriately
    public function test_manually_authored_approved_questions_count_toward_coverage(): void
    {
        $assessment = $this->singleTopicAssessment();
        $this->makeQuestion(['status' => 'approved', 'source' => 'human']);

        $gap = $this->gapService()->compute($assessment);

        $this->assertSame(4, $gap->topicDifficultyGaps[0]['missing']);
    }

    // 9. gap split preserves topic+difficulty+type as two independent, correctly-scoped projections
    public function test_gap_split_preserves_topic_difficulty_and_type_dimensions_independently(): void
    {
        $assessment = $this->assessmentWith(
            [
                ['topic_id' => $this->topicA->id, 'easy_count' => 2, 'medium_count' => 0, 'hard_count' => 0, 'session_ids' => []],
                ['topic_id' => $this->topicB->id, 'easy_count' => 0, 'medium_count' => 0, 'hard_count' => 3, 'session_ids' => []],
            ],
            ['single_choice' => 3, 'open_response' => 2],
        );

        $gap = $this->gapService()->compute($assessment);

        $byTopicDifficulty = collect($gap->topicDifficultyGaps)->keyBy(fn ($r) => $r['topic_id'].'|'.$r['difficulty']);
        $this->assertSame(2, $byTopicDifficulty[$this->topicA->id.'|easy']['missing']);
        $this->assertSame(3, $byTopicDifficulty[$this->topicB->id.'|hard']['missing']);

        $byType = collect($gap->typeGaps)->keyBy('question_type');
        $this->assertSame(3, $byType['single_choice']['missing']);
        $this->assertSame(2, $byType['open_response']['missing']);

        $this->assertSame(5, $gap->topicDifficultyMissingTotal());
        $this->assertSame(5, $gap->typeMissingTotal());
    }

    public function test_full_coverage_reports_covered(): void
    {
        $assessment = $this->singleTopicAssessment(easy: 2, type: 'single_choice', typeCount: 2);
        $this->makeQuestion(['status' => 'approved']);
        $this->makeQuestion(['status' => 'draft', 'source' => 'ai']);

        $gap = $this->gapService()->compute($assessment);

        $this->assertTrue($gap->isCovered());
        $this->assertSame(0, $gap->displayRemaining());
    }

    public function test_type_coverage_is_capped_by_slot_difficulty_capacity(): void
    {
        $assessment = $this->assessmentWith(
            [['topic_id' => $this->topicA->id, 'easy_count' => 0, 'medium_count' => 0, 'hard_count' => 1, 'session_ids' => []]],
            ['true_false' => 2],
        );

        $this->makeQuestion(['type' => 'true_false', 'difficulty' => 'hard', 'status' => 'approved']);
        $this->makeQuestion(['type' => 'true_false', 'difficulty' => 'hard', 'status' => 'approved']);

        $gap = $this->gapService()->compute($assessment);

        $byType = collect($gap->typeGaps)->keyBy('question_type');
        $this->assertSame(1, $byType['true_false']['approved']);
        $this->assertSame(1, $byType['true_false']['missing']);
        $this->assertFalse($gap->isCovered());
    }
}

