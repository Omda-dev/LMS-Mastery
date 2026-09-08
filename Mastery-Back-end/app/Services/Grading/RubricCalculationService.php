<?php

namespace App\Services\Grading;

use App\Models\RubricCriterion;
use Illuminate\Support\Collection;

class RubricCalculationService
{
    /**
     * Calculate total marks awarded from criterion-level grades.
     *
     * @param array<int, array{rubric_criterion_id: string, marks_awarded: float|int, comment?: ?string}> $criterionGrades
     */
    public function calculateTotal(array $criterionGrades): float
    {
        $criterionIds = collect($criterionGrades)->pluck('rubric_criterion_id')->filter()->all();
        $criteria = RubricCriterion::query()->whereIn('id', $criterionIds)->get()->keyBy('id');

        $total = 0.0;
        foreach ($criterionGrades as $grade) {
            $criterionId = $grade['rubric_criterion_id'] ?? null;
            $marks = (float) ($grade['marks_awarded'] ?? 0);

            if ($criterionId && isset($criteria[$criterionId])) {
                $maxMarks = (float) $criteria[$criterionId]->max_marks;
                $marks = min($marks, $maxMarks);
            }

            $total += $marks;
        }

        return round($total, 2);
    }
}
