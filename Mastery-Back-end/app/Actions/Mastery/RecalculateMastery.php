<?php

namespace App\Actions\Mastery;

use App\Models\MasteryEvidence;
use App\Models\MasteryScore;
use App\Services\Mastery\MasteryCalculationService;
use App\Events\MasteryScoreChanged;

class RecalculateMastery
{
    public function __construct(
        private readonly MasteryCalculationService $calculator,
    ) {}

    public function handle(
        string $studentId,
        string $topicId
    ): MasteryScore {
        $evidence = MasteryEvidence::query()
            ->where('student_id', $studentId)
            ->where('topic_id', $topicId)
            ->orderBy('observed_at')
            ->get();

        $result = $this->calculator->calculate($evidence);

        $masteryScore = MasteryScore::query()->updateOrCreate(
            [
                'student_id' => $studentId,
                'topic_id' => $topicId,
            ],
            [
                'score' => $result['score'],
                'band' => $result['band'],
                'confidence' => $result['confidence'],
                'evidence_count' => $result['evidence_count'],
                'calculated_at' => now(),
            ]
        );

        MasteryScoreChanged::dispatch($masteryScore);
        return $masteryScore;
    }
}
