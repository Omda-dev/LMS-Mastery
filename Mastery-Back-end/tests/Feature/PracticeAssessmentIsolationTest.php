<?php

namespace Tests\Feature;

use App\Actions\Practice\PublishPracticeAssessment;
use App\Enums\AssessmentStatus;
use App\Enums\GroupType;
use App\Models\Assessment;
use App\Models\MasteryGroup;
use App\Models\Question;
use App\Models\Student;
use App\Models\Topic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A practice paper is sat in the exam player like any other assessment, so it
 * travels through the same visibility rules every assessment does. Those rules
 * used to say that an assessment with no assigned group belongs to everyone —
 * which is exactly what a paper generated for one student's daily plan looks
 * like. These tests hold the line that made it safe to publish them.
 */
class PracticeAssessmentIsolationTest extends TestCase
{
    use RefreshDatabase;

    private User $author;

    protected function setUp(): void
    {
        parent::setUp();

        // The machine account an AI-generated paper is authored under.
        $this->author = User::factory()->create([
            'email' => \App\Support\AiServiceAccount::EMAIL,
            'name' => \App\Support\AiServiceAccount::NAME,
        ]);
    }

    private function student(string $name): Student
    {
        return Student::query()->create([
            'user_id' => User::factory()->create()->id,
            'full_name' => $name,
            'external_id' => 'STD-'.uniqid(),
        ]);
    }

    /** @return array<int, Question> */
    private function questions(int $count, string $prefix): array
    {
        $topic = Topic::query()->create([
            'name' => $prefix.' topic '.uniqid(),
            'kind' => Topic::KIND_TOPIC,
            'status' => Topic::STATUS_ACTIVE,
        ]);

        $made = [];
        for ($i = 1; $i <= $count; $i++) {
            $made[] = Question::query()->create([
                'topic_id' => $topic->id,
                'type' => 'single_choice',
                'content' => "{$prefix} question {$i}",
                'options' => ['a', 'b', 'c', 'd'],
                'correct_answer' => ['a'],
                'status' => 'draft',
                'source' => 'ai',
                'difficulty' => 'medium',
                'mark' => 1,
            ]);
        }

        return $made;
    }

    public function test_a_daily_plan_paper_is_visible_only_to_the_student_it_was_planned_for(): void
    {
        $owner = $this->student('Owner');
        $other = $this->student('Other');

        $assessment = app(PublishPracticeAssessment::class)->handle(
            title: 'Daily Plan · Priority 1 — Recursion',
            questions: $this->questions(3, 'Plan'),
            student: $owner,
        );

        $this->assertNotNull($assessment);

        $visibleToOwner = Assessment::query()->visibleToStudent($owner)->pluck('id');
        $visibleToOther = Assessment::query()->visibleToStudent($other)->pluck('id');

        $this->assertTrue($visibleToOwner->contains($assessment->id));
        $this->assertFalse(
            $visibleToOther->contains($assessment->id),
            'a plan written for one student must not be readable by another',
        );
    }

    public function test_a_smart_group_paper_reaches_members_and_nobody_else(): void
    {
        $member = $this->student('Member');
        $stranger = $this->student('Stranger');

        $group = MasteryGroup::query()->create([
            'name' => 'Remediation',
            'type' => GroupType::SMART->value,
            'status' => 'active',
            'created_by' => $this->author->id,
        ]);
        $group->smartGroupMemberships()->create([
            'student_id' => $member->id,
            'source' => 'ai',
            'matched_at' => now(),
        ]);

        $assessment = app(PublishPracticeAssessment::class)->handle(
            title: 'Smart Group — Recursion',
            questions: $this->questions(2, 'Group'),
            group: $group,
        );

        $this->assertTrue(Assessment::query()->visibleToStudent($member)->pluck('id')->contains($assessment->id));
        $this->assertFalse(Assessment::query()->visibleToStudent($stranger)->pluck('id')->contains($assessment->id));
    }

    public function test_each_paper_carries_only_its_own_questions(): void
    {
        $student = $this->student('Owner');

        $first = app(PublishPracticeAssessment::class)->handle(
            title: 'Daily Plan · Priority 1',
            questions: $this->questions(3, 'First'),
            student: $student,
        );
        $second = app(PublishPracticeAssessment::class)->handle(
            title: 'Daily Plan · Priority 2',
            questions: $this->questions(4, 'Second'),
            student: $student,
        );

        $firstIds = $first->forms()->first()->formQuestions()->pluck('question_id');
        $secondIds = $second->forms()->first()->formQuestions()->pluck('question_id');

        $this->assertCount(3, $firstIds);
        $this->assertCount(4, $secondIds);
        $this->assertEmpty(
            $firstIds->intersect($secondIds),
            'two practice sets for the same student must not share a question',
        );
    }

    public function test_a_practice_paper_allows_one_attempt_and_is_not_graded(): void
    {
        $assessment = app(PublishPracticeAssessment::class)->handle(
            title: 'Daily Plan · Priority 1',
            questions: $this->questions(1, 'Single'),
            student: $this->student('Owner'),
        );

        $this->assertSame(1, (int) $assessment->attempt_limit);
        $this->assertFalse((bool) $assessment->is_graded);
        $this->assertSame(AssessmentStatus::PUBLISHED->value, $assessment->status->value);
    }

    public function test_an_empty_set_publishes_nothing(): void
    {
        $this->assertNull(
            app(PublishPracticeAssessment::class)->handle(
                title: 'Daily Plan · Priority 1',
                questions: [],
                student: $this->student('Owner'),
            ),
            'an empty paper would appear in the assessments tab and open onto nothing',
        );
    }

    public function test_an_ordinary_assessment_without_an_audience_is_unaffected(): void
    {
        $student = $this->student('Anyone');

        $open = Assessment::query()->create([
            'title' => 'Open to all',
            'type' => 'course_exam',
            'status' => AssessmentStatus::PUBLISHED->value,
            'is_graded' => true,
            'created_by' => $this->author->id,
        ]);

        $this->assertTrue(
            Assessment::query()->visibleToStudent($student)->pluck('id')->contains($open->id),
            'assessments that name no audience keep their previous behaviour',
        );
    }
}
