<?php

namespace Tests\Feature;

use App\Actions\Grading\CorrectGrade;
use App\Actions\Grading\GradeObjectiveAnswer;
use App\Actions\Grading\GradeShortAnswer;
use App\Actions\Grading\ScheduleAssessmentResultRelease;
use App\Actions\Mastery\RecalculateMastery;
use App\Actions\Groups\ReevaluateSmartGroupsForStudent;
use App\Events\MasteryEvidenceChanged;
use App\Events\MasteryScoreChanged;
use App\Listeners\RecalculateStudentMastery;
use App\Listeners\ReevaluateSmartGroupsAfterMasteryChanged;
use App\Models\Assessment;
use App\Models\AssessmentForm;
use App\Models\AssessmentResultRelease;
use App\Models\Attempt;
use App\Models\AttemptAnswer;
use App\Models\FormItem;
use App\Models\MasteryEvidence;
use App\Models\MasteryScore;
use App\Models\Question;
use App\Models\QuestionVersion;
use App\Models\Student;
use App\Models\Topic;
use App\Models\User;
use App\Services\Mastery\MasteryCalculationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class Sprint3GradingAndMasteryTest extends TestCase
{
    use RefreshDatabase;

    private function createAttemptAnswer(array $answer = ['A']): AttemptAnswer
    {
        $user = User::factory()->create();
        $student = Student::query()->create([
            'user_id' => $user->id,
            'external_id' => 'STD-'.$user->id,
            'full_name' => 'Student '.$user->id,
            'status' => 'active',
        ]);

        $assessment = Assessment::query()->create([
            'created_by' => $user->id,
            'title' => 'Quiz',
            'type' => 'graded',
            'status' => 'published',
            'is_graded' => true,
        ]);

        $form = AssessmentForm::query()->create([
            'assessment_id' => $assessment->id,
            'form_index' => 1,
            'version' => '1',
            'deterministic_seed' => 'seed-1',
        ]);

        $topic = Topic::query()->create([
            'crm_external_id' => 'TOP-ALG',
            'name' => 'Algebra',
            'is_active' => true,
        ]);

        $question = Question::query()->create([
            'topic_id' => $topic->id,
            'source' => 'human_authored',
            'status' => 'approved',
            'difficulty' => 'easy',
            'mark' => 10,
            'language' => 'en',
        ]);

        $version = QuestionVersion::query()->create([
            'question_id' => $question->id,
            'version' => 1,
            'type' => 'single_choice',
            'answer_key' => ['A'],
            'configuration' => [],
        ]);

        $formItem = FormItem::query()->create([
            'form_id' => $form->id,
            'question_version_id' => $version->id,
            'position' => 1,
            'option_order_seed' => 'seed-1',
        ]);

        $attempt = Attempt::query()->create([
            'assessment_id' => $assessment->id,
            'form_id' => $form->id,
            'student_id' => $student->id,
            'started_at' => now()->subMinute(),
            'state' => 'submitted',
            'submitted_at' => now(),
        ]);

        return AttemptAnswer::query()->create([
            'attempt_id' => $attempt->id,
            'form_item_id' => $formItem->id,
            'question_version_id' => $version->id,
            'answer' => $answer,
            'grading_status' => 'pending',
        ]);
    }

    public function test_objective_grading_sets_marks_and_auto_status(): void
    {
        $answer = $this->createAttemptAnswer(['A']);

        $graded = app(GradeObjectiveAnswer::class)->handle($answer, true);

        $this->assertSame('auto_graded', $graded->grading_status->value);
        $this->assertSame('automatic', $graded->grading_source->value);
        $this->assertSame('10.00', (string) $graded->marks_awarded);
    }

    public function test_short_answer_borderline_requires_manual_review(): void
    {
        $answer = $this->createAttemptAnswer(['AB']);

        $graded = app(GradeShortAnswer::class)->handle($answer, 85.0);

        $this->assertSame('review_required', $graded->grading_status->value);
        $this->assertNull($graded->marks_awarded);
    }

    public function test_correct_grade_writes_audit_and_updates_marks(): void
    {
        $answer = $this->createAttemptAnswer(['A']);

        $updated = app(CorrectGrade::class)->handle(
            $answer,
            7.5,
            (string) User::factory()->create()->id,
            'Manual correction'
        );

        $this->assertSame('7.50', (string) $updated->marks_awarded);
        $this->assertDatabaseHas('grade_change_audits', [
            'attempt_answer_id' => $answer->id,
            'reason' => 'Manual correction',
        ]);
    }

    public function test_schedule_result_release_creates_pending_release(): void
    {
        $user = User::factory()->create();
        $student = Student::query()->create([
            'user_id' => $user->id,
            'external_id' => 'STD-X',
            'full_name' => 'Student X',
            'status' => 'active',
        ]);
        $assessment = Assessment::query()->create([
            'created_by' => $user->id,
            'title' => 'Exam',
            'type' => 'graded',
            'status' => 'published',
            'is_graded' => true,
        ]);

        $attempt = Attempt::query()->create([
            'assessment_id' => $assessment->id,
            'student_id' => $student->id,
            'form_id' => AssessmentForm::query()->create([
                'assessment_id' => $assessment->id,
                'form_index' => 1,
                'version' => '1',
                'deterministic_seed' => 'seed-x',
            ])->id,
            'state' => 'submitted',
            'started_at' => now()->subHour(),
            'submitted_at' => now(),
        ]);

        $release = app(ScheduleAssessmentResultRelease::class)->handle(
            $assessment,
            now()->addDay()->toDateTimeString()
        );

        $this->assertInstanceOf(AssessmentResultRelease::class, $release);
        $this->assertDatabaseHas('assessment_result_releases', [
            'assessment_id' => $assessment->id,
            'attempt_id' => $attempt->id,
            'status' => 'pending',
            'release_mode' => 'scheduled',
        ]);
    }

    public function test_mastery_evidence_listener_recalculates_score(): void
    {
        $student = Student::query()->create([
            'user_id' => User::factory()->create()->id,
            'external_id' => 'STD-L',
            'full_name' => 'Learner L',
            'status' => 'active',
        ]);
        $topic = Topic::query()->create([
            'crm_external_id' => 'TOP-GEO',
            'name' => 'Geometry',
            'is_active' => true,
        ]);
        $evidence = MasteryEvidence::query()->create([
            'student_id' => $student->id,
            'topic_id' => $topic->id,
            'raw_score' => 88,
            'difficulty_weight' => 1,
            'recency_weight' => 1,
            'observation_weight' => 1,
            'contribution_weight' => 1,
            'observed_at' => now(),
        ]);

        $fake = new class(app(MasteryCalculationService::class)) extends RecalculateMastery {
            public bool $called = false;

            public function __construct(MasteryCalculationService $calculator)
            {
                parent::__construct($calculator);
            }

            public function handle(string $studentId, string $topicId): \App\Models\MasteryScore
            {
                $this->called = true;

                return MasteryScore::query()->create([
                    'student_id' => $studentId,
                    'topic_id' => $topicId,
                    'score' => 88,
                    'band' => 'developing',
                    'confidence' => 0.5,
                    'evidence_count' => 1,
                    'calculated_at' => now(),
                ]);
            }
        };
        app()->instance(RecalculateMastery::class, $fake);

        app(RecalculateStudentMastery::class)->handle(new MasteryEvidenceChanged($evidence));

        $this->assertTrue($fake->called);
        $this->assertDatabaseHas('mastery_scores', [
            'student_id' => $student->id,
            'topic_id' => $topic->id,
        ]);
    }

    public function test_mastery_score_listener_triggers_smart_group_reevaluation(): void
    {
        $masteryScore = MasteryScore::query()->create([
            'student_id' => Student::query()->create([
                'user_id' => User::factory()->create()->id,
                'external_id' => 'STD-R',
                'full_name' => 'Learner R',
                'status' => 'active',
            ])->id,
            'topic_id' => Topic::query()->create([
                'crm_external_id' => 'TOP-FUNC',
                'name' => 'Functions',
                'is_active' => true,
            ])->id,
            'score' => 81,
            'band' => 'strong',
            'confidence' => 0.9,
            'evidence_count' => 4,
            'calculated_at' => now(),
        ]);

        $fake = new class extends ReevaluateSmartGroupsForStudent {
            public bool $called = false;

            public function handle(string $studentId): void
            {
                $this->called = true;
            }
        };
        app()->instance(ReevaluateSmartGroupsForStudent::class, $fake);

        app(ReevaluateSmartGroupsAfterMasteryChanged::class)->handle(
            new MasteryScoreChanged($masteryScore)
        );

        $this->assertTrue($fake->called);
    }

    public function test_recent_evidence_outweighs_stale_evidence(): void
    {
        config(['mastery.recency_half_life_days' => 30]);

        $recent = $this->weightedEvidence(rawScore: 1.0, ageDays: 0);
        $stale = $this->weightedEvidence(rawScore: 0.0, ageDays: 180);

        $result = app(MasteryCalculationService::class)
            ->calculate(collect([$recent, $recent, $stale]));

        // The fresh full-mark answers should dominate the 6-month-old zero.
        $this->assertGreaterThan(90, (float) $result['score']);
    }

    public function test_harder_questions_carry_more_weight(): void
    {
        $hard = $this->weightedEvidence(rawScore: 1.0, ageDays: 0, difficultyWeight: 1.2);
        $easy = $this->weightedEvidence(rawScore: 0.0, ageDays: 0, difficultyWeight: 0.8);

        $result = app(MasteryCalculationService::class)
            ->calculate(collect([$hard, $hard, $hard, $easy]));

        // 3 correct hard (1.2 each) vs 1 wrong easy (0.8): weighted mean = 3.6 / 4.4.
        $this->assertEqualsWithDelta(81.8, (float) $result['score'], 0.5);
    }

    private function weightedEvidence(float $rawScore, int $ageDays, float $difficultyWeight = 1.0): MasteryEvidence
    {
        return (new MasteryEvidence)->forceFill([
            'raw_score' => $rawScore,
            'difficulty_weight' => $difficultyWeight,
            'recency_weight' => 1,
            'observation_weight' => 1,
            'observed_at' => now()->subDays($ageDays),
        ]);
    }

    public function test_mastery_score_change_records_one_daily_history_snapshot(): void
    {
        $student = Student::query()->create([
            'user_id' => User::factory()->create()->id,
            'external_id' => 'STD-SNAP',
            'full_name' => 'Snapshot Learner',
            'status' => 'active',
        ]);
        $topic = Topic::query()->create([
            'crm_external_id' => 'TOP-SNAP',
            'name' => 'Trigonometry',
            'is_active' => true,
        ]);

        $score = MasteryScore::query()->create([
            'student_id' => $student->id,
            'topic_id' => $topic->id,
            'score' => 40,
            'band' => 'weak',
            'confidence' => 0.4,
            'evidence_count' => 2,
            'calculated_at' => now(),
        ]);

        MasteryScoreChanged::dispatch($score);
        $score->update(['score' => 62, 'band' => 'developing']);
        MasteryScoreChanged::dispatch($score->fresh());

        $this->assertDatabaseCount('mastery_score_snapshots', 1);
        $this->assertDatabaseHas('mastery_score_snapshots', [
            'mastery_score_id' => $score->id,
            'score' => '62.00',
            'band' => 'developing',
        ]);
    }
}
