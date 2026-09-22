<?php

namespace Tests\Feature;

use App\Models\Student;
use App\Models\Topic;
use App\Models\User;
use App\Services\Planning\DailyPlanValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The planner's prompt carries a worked JSON example whose session_id is the
 * literal "1", and the model copies it whenever it is not firmly grounded. Every
 * item then named a session the student could not reach, the validator refused
 * the lot, and the student was handed an empty plan.
 *
 * An invented session id must cost the item its session reference, not the item.
 */
class DailyPlanInventedSessionTest extends TestCase
{
    use RefreshDatabase;

    private function student(): Student
    {
        $user = User::factory()->create();

        return Student::query()->create([
            'user_id' => $user->id,
            'full_name' => 'Planner Student',
            'external_id' => 'STD-'.uniqid(),
            'available_minutes_per_day' => 120,
        ]);
    }

    private function topic(): Topic
    {
        return Topic::query()->create([
            'name' => 'Attention Mechanisms',
            'kind' => Topic::KIND_TOPIC,
            'status' => Topic::STATUS_ACTIVE,
        ]);
    }

    public function test_an_invented_session_id_keeps_the_item_anchored_to_its_topic(): void
    {
        $student = $this->student();
        $topic = $this->topic();

        $result = app(DailyPlanValidator::class)->validate(
            [
                'date' => '2026-09-22',
                'items' => [[
                    // Straight out of the prompt's example block.
                    'session_id' => '1',
                    'topic_id' => $topic->id,
                    'activity_type' => 'practice',
                    'estimated_minutes' => 30,
                ]],
            ],
            $student,
            '2026-09-22',
            ['sessions' => [], 'weak_mastery' => []],
        );

        $this->assertCount(1, $result['items'], 'the item survived without its invented session');
        $this->assertNull($result['items'][0]['session_id']);
        $this->assertSame($topic->id, $result['items'][0]['topic_id']);
        $this->assertNotEmpty($result['errors'], 'the substitution is still reported');
    }

    public function test_an_invented_session_id_with_no_usable_topic_is_still_refused(): void
    {
        $student = $this->student();

        $result = app(DailyPlanValidator::class)->validate(
            [
                'date' => '2026-09-22',
                'items' => [[
                    'session_id' => '1',
                    'activity_type' => 'practice',
                    'estimated_minutes' => 30,
                ]],
            ],
            $student,
            '2026-09-22',
            ['sessions' => [], 'weak_mastery' => []],
        );

        $this->assertSame([], $result['items'], 'an item anchored to nothing is not kept');
    }

    public function test_a_real_session_is_untouched(): void
    {
        $student = $this->student();
        $topic = $this->topic();
        $sessionId = (string) \Illuminate\Support\Str::uuid7();

        $result = app(DailyPlanValidator::class)->validate(
            [
                'date' => '2026-09-22',
                'items' => [[
                    'session_id' => $sessionId,
                    'activity_type' => 'practice',
                    'estimated_minutes' => 30,
                ]],
            ],
            $student,
            '2026-09-22',
            [
                'sessions' => [[
                    'session_id' => $sessionId,
                    'topic_id' => $topic->id,
                    'priority' => 1,
                ]],
                'weak_mastery' => [],
            ],
        );

        $this->assertCount(1, $result['items']);
        $this->assertSame($sessionId, $result['items'][0]['session_id']);
        $this->assertSame([], $result['errors']);
    }
}
