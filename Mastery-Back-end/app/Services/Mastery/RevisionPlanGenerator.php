<?php

namespace App\Services\Mastery;

use App\Models\PlanItem;
use App\Models\RevisionPlan;
use App\Models\Student;
use Illuminate\Support\Facades\DB;

class RevisionPlanGenerator
{
    public function generate(Student $student, int $topicLimit = 7, int $horizonDays = 14): ?RevisionPlan
    {
        $weakTopics = $student->masteryScores()
            ->with('topic')
            ->orderBy('score')
            ->orderBy('calculated_at')
            ->limit($topicLimit)
            ->get()
            ->filter(fn ($score) => $score->topic_id && (float) $score->score < 80);

        if ($weakTopics->isEmpty()) {
            return null;
        }

        return DB::transaction(function () use ($student, $weakTopics, $horizonDays) {
            $plan = RevisionPlan::query()->create([
                'student_id' => $student->id,
                'horizon_end' => now()->addDays($horizonDays)->toDateString(),
            ]);

            foreach ($weakTopics->values() as $index => $score) {
                PlanItem::query()->create([
                    'plan_id' => $plan->id,
                    'topic_id' => $score->topic_id,
                    'scheduled_date' => now()->addDays($index)->toDateString(),
                    'status' => 'pending',
                ]);
            }

            return $plan->load('items.topic');
        });
    }
}
