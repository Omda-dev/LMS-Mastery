<?php

namespace App\Actions\Mastery;

use App\Events\MasteryEvidenceChanged;
use App\Models\AttemptAnswer;
use App\Models\MasteryEvidence;

class CreateMasteryEvidence
{
    public function handle(
        AttemptAnswer $answer,
        string $topicId
    ): MasteryEvidence {
        $attempt = $answer->attempt()->first() ?? $answer->attempt;
        $maxMarks = (float) (
            $answer->assessmentFormQuestion?->points
            ?? data_get($answer->assessmentFormQuestion?->question_snapshot, 'marks')
            ?? $answer->questionVersion?->question?->mark
            ?? $answer->questionVersion?->question?->default_points
            ?? 0
        );
        $awarded = (float) ($answer->marks_awarded ?? $answer->score ?? 0);
        $rawScore = $maxMarks > 0
            ? min(1, max(0, $awarded / $maxMarks))
            : min(1, max(0, $awarded));

        $evidence = MasteryEvidence::query()->updateOrCreate(
            [
                'attempt_answer_id' => $answer->id,
                'topic_id' => $topicId,
            ],
            [
                'student_id' => $attempt->student_id,
                'raw_score' => $rawScore,
                'difficulty_weight' => $this->difficultyWeight($answer),
                // Recency decays with answer age; it is applied live during
                // recalculation, so the stored value stays neutral.
                'recency_weight' => 1,
                'observation_weight' => 1,
                'contribution_weight' => 1,
                'observed_at' => $answer->graded_at ?? now(),
            ]
        );

        MasteryEvidenceChanged::dispatch($evidence);

        return $evidence;
    }

    private function difficultyWeight(AttemptAnswer $answer): float
    {
        $difficulty = strtolower((string) (
            $answer->questionVersion?->question?->difficulty?->value
            ?? $answer->questionVersion?->question?->difficulty
            ?? $answer->assessmentFormQuestion?->question?->difficulty?->value
            ?? $answer->assessmentFormQuestion?->question?->difficulty
            ?? data_get($answer->assessmentFormQuestion?->question_snapshot, 'difficulty')
            ?? 'medium'
        ));

        $weights = (array) config('mastery.difficulty_weights');

        return (float) ($weights[$difficulty] ?? 1.0);
    }
}
