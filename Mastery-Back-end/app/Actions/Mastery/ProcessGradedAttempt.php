<?php

namespace App\Actions\Mastery;

use App\Models\Attempt;

class ProcessGradedAttempt
{
    public function __construct(
        private readonly CreateMasteryEvidence $createEvidence,
    ) {}

    public function handle(Attempt $attempt): void
    {
        $attempt->loadMissing([
            'answers.questionVersion.question',
            'answers.assessmentFormQuestion.question',
        ]);

        foreach ($attempt->answers as $answer) {
        $topicId = $answer->questionVersion?->question?->topic_id
            ?? $answer->assessmentFormQuestion?->question?->topic_id
            ?? data_get($answer->assessmentFormQuestion?->question_snapshot, 'topic_id');

            if ($topicId) {
                $this->createEvidence->handle(
                    $answer,
                    $topicId
                );
            }
        }
    }
}
