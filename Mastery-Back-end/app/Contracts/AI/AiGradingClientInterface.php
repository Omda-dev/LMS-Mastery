<?php

namespace App\Contracts\AI;

use App\Models\AttemptAnswer;

interface AiGradingClientInterface
{
    /**
     * Return an AI grading proposal payload or null when the model declines.
     *
     * @return array{
     *     proposed_marks: float|int|string,
     *     confidence: float|int|string,
     *     justification: string,
     *     model_version: string
     * }|null
     */
    public function proposeGrade(AttemptAnswer $answer): ?array;
}
