<?php

namespace App\Services\Assessment;

use App\Models\Assessment;

class BlueprintInspector
{
    public function reasons(Assessment $assessment): array
    {
        $blueprint = $assessment->blueprint;
        if (! $blueprint) {
            return ['missing_blueprint'];
        }

        $reasons = [];
        $rows = $blueprint->rows;
        $typeCounts = $blueprint->typeCounts;
        $weight = (float) $rows->sum('weight_percentage');
        $rowItems = $rows->sum(fn ($row) => $row->easy_count + $row->medium_count + $row->hard_count);
        $typeItems = $typeCounts->sum('item_count');

        if (abs($weight - 100) > 0.001) {
            $reasons[] = 'topic_weights';
        }
        if ($rowItems < 1) {
            $reasons[] = 'item_distribution';
        }
        if ($rowItems !== $typeItems) {
            $reasons[] = 'question_type_counts';
        }
        if ((float) $blueprint->total_marks <= 0) {
            $reasons[] = 'total_marks';
        }

        return $reasons;
    }

    public function complete(Assessment $assessment): bool
    {
        return $this->reasons($assessment) === [];
    }
}
