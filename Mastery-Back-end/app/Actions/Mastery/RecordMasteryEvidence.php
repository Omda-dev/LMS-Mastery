<?php

namespace App\Actions\Mastery;

use App\Models\AttemptAnswer;
use App\Models\MasteryEvidence;
use Illuminate\Support\Facades\DB;

class RecordMasteryEvidence
{
    public function handle(
        AttemptAnswer $answer,
        string $topicId,
        array $weights = [],
    ): MasteryEvidence {
        return DB::transaction(function () use (
            $answer,
            $topicId,
            $weights
        ) {
            return MasteryEvidence::query()->create([
                'student_id' => $answer->attempt->student_id,
                'topic_id' => $topicId,
                'attempt_answer_id' => $answer->id,
                'raw_score' => $answer->score ?? 0,
                'difficulty_weight' => $weights['difficulty'] ?? 1,
                'recency_weight' => $weights['recency'] ?? 1,
                'observation_weight' => $weights['observation'] ?? 1,
                'contribution_weight' => $weights['contribution'] ?? 1,
                'observed_at' => $answer->graded_at ?? now(),
            ]);
        });
    }
}