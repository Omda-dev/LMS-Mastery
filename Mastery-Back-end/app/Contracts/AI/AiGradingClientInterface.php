<?php

namespace App\Contracts\AI;

use App\Models\AttemptAnswer;

interface AiGradingClientInterface
{
    /**
     * Send {question_id, student_answer, mark} for this answer to the
     * external AI grading service and return an already-validated proposal,
     * or null when the model declines, the service is disabled/unreachable,
     * or the raw {question_id, grade, max_mark, why} response fails
     * validation (question_id mismatch, grade out of [0, mark], max_mark
     * mismatch, or missing/blank why — see App\Services\AI\HttpAiGradingClient
     * for the exact checks). Implementations MUST validate before returning
     * — a caller receiving a non-null result should be able to persist it
     * directly.
     *
     * `confidence` is nullable: the approved AI contract does not return a
     * confidence score, and callers must never fabricate one (never 1.0 /
     * 100%) — see App\Actions\Grading\CreateGradeProposal.
     *
     * @return array{
     *     proposed_marks: float,
     *     confidence: float|null,
     *     justification: string,
     *     model_version: string|null
     * }|null
     */
    public function proposeGrade(AttemptAnswer $answer): ?array;
}
