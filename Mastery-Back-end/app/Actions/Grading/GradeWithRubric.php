<?php

namespace App\Actions\Grading;

use App\Enums\GradingSource;
use App\Enums\GradingStatus;
use App\Models\AttemptAnswer;
use App\Models\AttemptAnswerCriterion;
use App\Models\RubricCriterion;
use App\Services\Grading\RubricCalculationService;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class GradeWithRubric
{
    public function __construct(
        private readonly RubricCalculationService $calculator,
    ) {}

    /**
     * @param array<int, array{rubric_criterion_id: string, marks_awarded: float|int, comment?: ?string}> $criterionGrades
     */
    public function handle(
        AttemptAnswer $answer,
        array $criterionGrades,
        string|int $actorId,
        ?string $feedback = null,
    ): AttemptAnswer {
        if (empty($criterionGrades)) {
            throw new InvalidArgumentException('At least one rubric criterion grade is required.');
        }

        return DB::transaction(function () use ($answer, $criterionGrades, $actorId, $feedback) {
            $criterionIds = collect($criterionGrades)->pluck('rubric_criterion_id')->all();
            $criteria = RubricCriterion::query()->whereIn('id', $criterionIds)->get()->keyBy('id');

            foreach ($criterionGrades as $grade) {
                $criterionId = $grade['rubric_criterion_id'] ?? null;
                $criterion = $criteria->get($criterionId);

                if (! $criterion) {
                    throw new InvalidArgumentException("Rubric criterion not found: {$criterionId}");
                }

                $marks = (float) ($grade['marks_awarded'] ?? 0);
                if ($marks < 0) {
                    throw new InvalidArgumentException("Marks awarded cannot be negative.");
                }

                if ($marks > (float) $criterion->max_marks) {
                    throw new InvalidArgumentException(
                        "Marks awarded ({$marks}) exceeds criterion max marks ({$criterion->max_marks})."
                    );
                }

                AttemptAnswerCriterion::query()->updateOrCreate(
                    [
                        'attempt_answer_id' => $answer->id,
                        'rubric_criterion_id' => $criterionId,
                    ],
                    [
                        'marks_awarded' => $marks,
                        'comment' => $grade['comment'] ?? null,
                        'graded_by' => $actorId,
                    ]
                );
            }

            $totalMarks = $this->calculator->calculateTotal($criterionGrades);

            $answer->update([
                'marks_awarded' => $totalMarks,
                'grading_status' => GradingStatus::MANUALLY_GRADED,
                'grading_source' => GradingSource::MANUAL,
                'graded_by' => $actorId,
                'graded_at' => now(),
                'feedback' => $feedback ?? $answer->feedback,
            ]);

            return $answer->load('criteria.criterion');
        });
    }
}
