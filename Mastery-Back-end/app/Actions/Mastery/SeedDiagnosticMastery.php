<?php

namespace App\Actions\Mastery;

use App\Models\Attempt;
use App\Models\MasteryEvidence;
use Illuminate\Support\Facades\DB;
use App\Actions\Mastery\RecalculateMastery;

class SeedDiagnosticMastery
{
    public function handle(Attempt $attempt): void
    {
        DB::transaction(function () use ($attempt) {
            $attempt->load([
                'assessment',
                'answers.question',
            ]);

            if (! $attempt->assessment->is_diagnostic) {
                return;
            }

            foreach ($attempt->answers as $answer) {
                if ($answer->grading_status !== 'graded') {
                    continue;
                }

                $topicIds = $answer->question
                    ->topics()
                    ->pluck('topics.id');

                foreach ($topicIds as $topicId) {
                    MasteryEvidence::query()->create([
                        'student_id' => $attempt->student_id,
                        'topic_id' => $topicId,
                        'attempt_answer_id' => $answer->id,
                        'raw_score' => $answer->score ?? 0,
                        'difficulty_weight' => 1,
                        'recency_weight' => 1,
                        'observation_weight' => 1,
                        'contribution_weight' => 1,
                        'observed_at' => $answer->graded_at ?? now(),
                    ]);
                }
                app(RecalculateMastery::class)->handle(
                    $attempt->student_id,
                    $topicId
                );
            }
        });
    }
}
