<?php

namespace Tests\Feature;

use App\Actions\Planning\AttachAiPracticeSets;
use App\Models\DailyPlan;
use App\Models\DailyPlanItem;
use App\Models\Student;
use App\Models\Topic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A day's practice set has to be filed under the topic its own button sends,
 * or opening Practice from the plan filters every question straight back out.
 */
class AiPracticeSetTopicTest extends TestCase
{
    use RefreshDatabase;

    private function plan(): DailyPlan
    {
        $user = User::factory()->create();
        $student = Student::query()->create([
            'user_id' => $user->id,
            'external_id' => 'STD-TOPIC-1',
            'full_name' => 'Topic Probe',
            'status' => 'active',
        ]);

        return DailyPlan::query()->create([
            'student_id' => $student->id,
            'plan_date' => now()->toDateString(),
            'capacity_minutes' => 120,
            'total_minutes' => 0,
            'status' => 'active',
        ]);
    }

    private function sets(): array
    {
        return [[
            'priority' => 0,
            'questions' => [[
                'ai_question_id' => 'probe-topic-q1',
                'question_text' => 'Solve for x: 2x + 4 = 10.',
                'question_type' => 'mcq',
                'options' => ['1', '2', '3', '4'],
                'correct_answer' => '3',
            ]],
        ]];
    }

    public function test_the_practice_items_topic_wins_over_a_study_session_in_the_same_tier(): void
    {
        $plan = $this->plan();
        $studied = Topic::query()->create(['name' => 'Arrays & Objects', 'is_active' => true]);
        $drilled = Topic::query()->create(['name' => 'Algebra Basics', 'is_active' => true]);

        // Written in the order the planner emits them: the session first, then
        // the practice that drills a different topic.
        foreach ([['study_session', $studied], ['practice', $drilled]] as [$type, $topic]) {
            DailyPlanItem::query()->create([
                'plan_id' => $plan->id,
                'topic_id' => $topic->id,
                'scheduled_date' => $plan->plan_date,
                'activity_type' => $type,
                'priority' => 0,
                'estimated_minutes' => 60,
                'status' => 'pending',
            ]);
        }

        app(AttachAiPracticeSets::class)->handle($plan, $this->sets());

        $this->assertSame(
            $drilled->id,
            (string) $plan->practiceQuestions()->first()->topic_id,
            'The set must be filed under the practice item, not the session listed before it.',
        );
    }

    public function test_a_tier_with_only_a_session_still_files_the_set_under_it(): void
    {
        $plan = $this->plan();
        $topic = Topic::query()->create(['name' => 'Recursion', 'is_active' => true]);

        DailyPlanItem::query()->create([
            'plan_id' => $plan->id,
            'topic_id' => $topic->id,
            'scheduled_date' => $plan->plan_date,
            'activity_type' => 'study_session',
            'priority' => 0,
            'estimated_minutes' => 60,
            'status' => 'pending',
        ]);

        app(AttachAiPracticeSets::class)->handle($plan, $this->sets());

        $this->assertSame($topic->id, (string) $plan->practiceQuestions()->first()->topic_id);
    }

    public function test_a_plan_with_no_topic_at_all_leaves_the_question_untopiced(): void
    {
        $plan = $this->plan();

        $this->assertSame(1, app(AttachAiPracticeSets::class)->handle($plan, $this->sets()));
        $this->assertNull($plan->practiceQuestions()->first()->topic_id);
    }
}
