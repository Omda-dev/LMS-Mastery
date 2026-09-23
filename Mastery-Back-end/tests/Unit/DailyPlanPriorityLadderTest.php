<?php

namespace Tests\Unit;

use App\Services\Planning\DailyPlanPriorityEngine;
use PHPUnit\Framework\TestCase;

class DailyPlanPriorityLadderTest extends TestCase
{
    private DailyPlanPriorityEngine $engine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->engine = new DailyPlanPriorityEngine();
    }

    public function test_weak_topic_shifts_to_priority_0_when_no_exams_or_pins_exist(): void
    {
        $context = [
            'pinned_items' => [],
            'unfinished_items' => [],
            'shifted_items' => [],
            'exams' => [],
            'weak_mastery' => [
                ['topic_id' => 't1', 'topic_name' => 'Module 1', 'score' => 0],
            ],
            'sessions' => [
                ['session_id' => 's1', 'title' => 'Upcoming Session 1'],
            ],
        ];

        $compressed = $this->engine->compressPlanPriorities($context);

        $this->assertSame(0, $compressed['weak_mastery'][0]['priority']);
        $this->assertSame(1, $compressed['sessions'][0]['priority']);
    }

    public function test_exam_takes_priority_0_when_no_pinned_items(): void
    {
        $context = [
            'pinned_items' => [],
            'unfinished_items' => [],
            'shifted_items' => [],
            'exams' => [
                ['exam_id' => 'e1', 'due_at' => '2026-09-30'],
            ],
            'weak_mastery' => [
                ['topic_id' => 't1', 'score' => 45],
            ],
            'sessions' => [
                ['session_id' => 's1'],
            ],
        ];

        $compressed = $this->engine->compressPlanPriorities($context);

        $this->assertSame(0, $compressed['exams'][0]['priority']);
        $this->assertSame(1, $compressed['weak_mastery'][0]['priority']);
        $this->assertSame(2, $compressed['sessions'][0]['priority']);
    }

    public function test_pinned_session_is_deduplicated_from_candidate_sessions(): void
    {
        $context = [
            'pinned_items' => [
                ['session_id' => 'session-xyz', 'is_pinned' => true],
            ],
            'unfinished_items' => [],
            'shifted_items' => [],
            'exams' => [],
            'weak_mastery' => [],
            'sessions' => [
                ['session_id' => 'session-xyz'], // Duplicate!
                ['session_id' => 'session-abc'],
            ],
        ];

        $compressed = $this->engine->compressPlanPriorities($context);

        $this->assertSame(0, $compressed['pinned_items'][0]['priority']);
        $this->assertCount(1, $compressed['sessions']);
        $this->assertSame('session-abc', $compressed['sessions'][0]['session_id']);
        $this->assertSame(1, $compressed['sessions'][0]['priority']);
    }
}
