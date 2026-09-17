<?php

namespace App\Services\Grading;

use App\Models\Attempt;
use App\Models\AttemptAnswer;
use App\Models\Question;
use App\Services\CodeExecution\CodeExecutionService;
use App\Services\CodeExecution\CodeQuestionConfig;
use RuntimeException;
use App\Enums\GradingSource;
use App\Enums\GradingStatus;
use App\Enums\QuestionType;

class GradingService
{
    /**
     * Integration-audit Step 11: the exact epsilon this class always used
     * before per-question tolerance existed — kept as the explicit default
     * for any numeric question with no `tolerance` configured (backwards
     * compatible with every question authored before this phase).
     */
    private const DEFAULT_NUMERIC_TOLERANCE = 0.0001;

    public function __construct(private readonly CodeExecutionService $codeExecutionService)
    {
    }

    /**
     * Grades every answer's own deterministic/system outcome. Finalizing the
     * attempt (total score, graded_at, release, mastery pipeline) is a
     * SEPARATE, reusable concern — see App\Actions\Grading\FinalizeAttemptGrading,
     * the single place that logic now lives, called both right after this
     * pass (GradeAttempt) and after every later question-level grading
     * decision (manual grading, Grade Proposal accept/adjust/reject) — see
     * that class's own docblock for why. This method must never be called
     * again for an already-graded answer (e.g. from a later manual/proposal
     * decision) — it would silently re-run gradeShortAnswer()'s heuristic
     * over a human's own decision.
     */
    public function grade(Attempt $attempt): void
    {
        foreach ($attempt->answers as $answer) {
            $this->gradeAnswer($answer);
        }

        $this->finalizeAttempt($attempt);
    }

    private function gradeAnswer(AttemptAnswer $answer): void
    {
        $type = $this->questionType($answer);

        switch ($type) {
            case QuestionType::SINGLE_CHOICE:
                $this->gradeSingleChoice($answer);
                break;

            case QuestionType::MULTIPLE_RESPONSE:
                $this->gradeMultipleResponse($answer);
                break;

            case QuestionType::TRUE_FALSE:
                $this->gradeTrueFalse($answer);
                break;

            case QuestionType::NUMERIC:
                $this->gradeNumeric($answer);
                break;

            case QuestionType::SHORT_ANSWER:
                $this->gradeShortAnswer($answer);
                break;

            case QuestionType::OPEN_RESPONSE:
                $this->markForReview($answer);
                break;

            case QuestionType::CODE:
                $this->gradeCode($answer);
                break;

            default:
                throw new RuntimeException('The submitted answer has no supported question snapshot.');
        }
    }

    private function gradeSingleChoice(AttemptAnswer $answer): void
    {
        $correct = $this->answerKey($answer)[0] ?? null;
        $selected = $answer->answer[0] ?? null;
        $marks = $correct !== null && (string) $correct === (string) $selected ? $this->marks($answer) : 0;
        $answer->update([
            'marks_awarded' => $marks,
            'grading_status' => GradingStatus::AUTO_GRADED,
            'grading_source' => GradingSource::AUTOMATIC,
            'graded_at' => now(),
        ]);
    }

    private function gradeMultipleResponse(AttemptAnswer $answer): void
    {
        $correct = collect($this->answerKey($answer))->map(fn ($v) => (string) $v)->sort()->values()->all();
        $selected = collect($answer->answer ?? [])->map(fn ($v) => (string) $v)->sort()->values()->all();
        $answer->update([
            'marks_awarded' => $correct === $selected ? $this->marks($answer) : 0,
            'grading_status' => GradingStatus::AUTO_GRADED,
            'grading_source' => GradingSource::AUTOMATIC,
            'graded_at' => now(),
        ]);
    }

    private function gradeTrueFalse(AttemptAnswer $answer): void
    {
        $this->gradeSingleChoice($answer);
    }

    private function gradeNumeric(AttemptAnswer $answer): void
    {
        $correct = (float) ($this->answerKey($answer)[0] ?? 0);
        $selected = (float) ($answer->answer[0] ?? 0);
        $tolerance = $this->numericTolerance($answer);
        $answer->update([
            'marks_awarded' => abs($correct - $selected) <= $tolerance ? $this->marks($answer) : 0,
            'grading_status' => GradingStatus::AUTO_GRADED,
            'grading_source' => GradingSource::AUTOMATIC,
            'graded_at' => now(),
        ]);
    }

    /**
     * Integration-audit Step 11, revised after a version-drift finding:
     * per-question numeric tolerance is read from the LIVE
     * Question.correct_answer (`{correct, tolerance?, unit?}`) because the
     * frozen question_snapshot never carries `tolerance` at all (only the
     * flattened answer_key, via Question::normalizeAnswerKey() in
     * DeterministicAssemblyService — protected, not modified by this fix).
     *
     * That is only safe when the live Question has not been edited since
     * the delivered form was assembled — liveQuestionMatchesDeliveredVersion()
     * below proves that using version_at, which DeterministicAssemblyService
     * already stamps into every snapshot. When the question WAS edited
     * after assembly, the live tolerance is not trusted (we have no way to
     * recover what it was AT assembly time without touching the protected
     * snapshot-building code) — grading falls back to the original hardcoded
     * epsilon instead, exactly as if no tolerance had ever been configured.
     * This is a conservative default (stricter than any explicit tolerance
     * would be), never a value invented from nothing.
     *
     * Every numeric question that is never edited after its form is
     * assembled — the common case, and the only case for every question
     * authored before this fix — grades exactly as before.
     */
    private function numericTolerance(AttemptAnswer $answer): float
    {
        if (! $this->liveQuestionMatchesDeliveredVersion($answer)) {
            return self::DEFAULT_NUMERIC_TOLERANCE;
        }

        $correctAnswer = $answer->questionVersion?->question?->correct_answer
            ?? $answer->assessmentFormQuestion?->question?->correct_answer;

        $tolerance = is_array($correctAnswer) ? ($correctAnswer['tolerance'] ?? null) : null;

        return is_numeric($tolerance) && (float) $tolerance >= 0
            ? (float) $tolerance
            : self::DEFAULT_NUMERIC_TOLERANCE;
    }

    /**
     * True only when we can PROVE the live Question has not changed since
     * the delivered form's question_snapshot was frozen — compares the
     * snapshot's own `version_at` (DeterministicAssemblyService always sets
     * it to the question's `updated_at` at assembly time) against the live
     * question's current `updated_at`. No snapshot at all (the legacy,
     * never-actually-used QuestionVersion delivery path) has nothing to
     * drift against, so it is treated as safe rather than penalized.
     */
    private function liveQuestionMatchesDeliveredVersion(AttemptAnswer $answer): bool
    {
        $snapshot = $answer->assessmentFormQuestion?->question_snapshot;
        if (! is_array($snapshot) || ! array_key_exists('version_at', $snapshot)) {
            return true;
        }

        $liveUpdatedAt = $answer->assessmentFormQuestion?->question?->updated_at;
        if (! $liveUpdatedAt) {
            return true;
        }

        return $snapshot['version_at'] === $liveUpdatedAt->toISOString();
    }

    /**
     * Code V2. Two independent safety gates before a single test case ever
     * runs, both reusing pre-existing machinery rather than inventing new
     * mechanisms:
     *
     *   1. liveQuestionMatchesDeliveredVersion() — the SAME version_at check
     *      Concern 2 added for numeric tolerance. A code question's
     *      coding_config/test_cases/language are, like tolerance, never
     *      frozen into question_snapshot (only content/type/marks/options
     *      are — confirmed by reading DeterministicAssemblyService directly).
     *      Reading the LIVE Question.correct_answer is therefore only safe
     *      when it is provably unchanged since assembly; when it has
     *      drifted, this never falls back to a "conservative default" the
     *      way numeric tolerance does (there is no safe default source code
     *      grading behaviour) — it goes to REVIEW_REQUIRED instead, exactly
     *      the outcome Phase 7/11 require for an ambiguous/untrustworthy
     *      configuration. DeterministicAssemblyService itself is untouched.
     *
     *   2. CodeQuestionConfig::isExecutable() — a question with no allowed
     *      language or no test cases at all (every AI-generated code
     *      question before Code V2, and every manually-authored one, since
     *      neither ever set these) also safely resolves to REVIEW_REQUIRED
     *      via CodeExecutionService, never a hard error, never a zero.
     *
     * CodeExecutionService itself never executes anything in this process —
     * see its own docblock and CodeExecutionProviderInterface.
     */
    private function gradeCode(AttemptAnswer $answer): void
    {
        if (! $this->liveQuestionMatchesDeliveredVersion($answer)) {
            $this->recordCodeOutcome($answer, [
                'outcome' => 'review_required',
                'reason' => 'version_drift',
                'provider' => (string) config('code_execution.provider', 'null'),
                'tests_total' => 0,
                'tests_passed' => 0,
                'test_results' => [],
            ]);

            return;
        }

        $question = $answer->questionVersion?->question ?? $answer->assessmentFormQuestion?->question;
        $config = CodeQuestionConfig::fromCorrectAnswer($question?->correct_answer);
        $sourceCode = is_string($answer->answer[0] ?? null) ? $answer->answer[0] : (string) ($answer->answer[0] ?? '');

        $result = $this->codeExecutionService->run($config, $sourceCode);

        $this->recordCodeOutcome($answer, $result);
    }

    private function recordCodeOutcome(AttemptAnswer $answer, array $result): void
    {
        if ($result['outcome'] !== 'auto_graded') {
            $answer->update([
                'marks_awarded' => 0,
                'grading_status' => GradingStatus::REVIEW_REQUIRED,
                'grading_source' => null,
                'graded_at' => null,
                'execution_result' => $result,
            ]);

            return;
        }

        $maxMarks = $this->marks($answer);
        $ratio = $result['tests_total'] > 0 ? $result['tests_passed'] / $result['tests_total'] : 0.0;

        $answer->update([
            'marks_awarded' => round($maxMarks * $ratio, 2),
            'grading_status' => GradingStatus::AUTO_GRADED,
            'grading_source' => GradingSource::AUTOMATIC,
            'graded_at' => now(),
            'execution_result' => $result,
        ]);
    }

    private function gradeShortAnswer(AttemptAnswer $answer): void
    {
        $expected = strtolower(trim((string) ($this->answerKey($answer)[0] ?? '')));
        $given = strtolower(trim((string) ($answer->answer[0] ?? '')));
        similar_text($expected, $given, $similarity);

        if ($similarity >= 90) {
            $answer->update([
                'marks_awarded' => $this->marks($answer),
                'grading_status' => GradingStatus::MANUALLY_GRADED,
                'grading_source' => GradingSource::MANUAL,
                'graded_at' => now(),
            ]);
            return;
        }

        $answer->update([
            'marks_awarded' => 0,
            'grading_status' => GradingStatus::REVIEW_REQUIRED,
            'grading_source' => null,
            'graded_at' => null,
        ]);
    }

    private function markForReview(AttemptAnswer $answer): void
    {
        $answer->update([
            'marks_awarded' => 0,
            'grading_status' => GradingStatus::REVIEW_REQUIRED,
            'grading_source' => null,
            'graded_at' => null,
        ]);
    }

    private function questionType(AttemptAnswer $answer): ?QuestionType
    {
        return $answer->deliveredQuestionType();
    }

    private function answerKey(AttemptAnswer $answer): array
    {
        $key = $answer->questionVersion?->answer_key
            ?? $answer->assessmentFormQuestion?->question_snapshot['answer_key']
            ?? $answer->assessmentFormQuestion?->question?->correct_answer
            ?? [];

        return Question::normalizeAnswerKey($key);
    }

    private function marks(AttemptAnswer $answer): float
    {
        return (float) (
            $answer->questionVersion?->question?->mark
            ?? $answer->assessmentFormQuestion?->points
            ?? $answer->assessmentFormQuestion?->question_snapshot['marks']
            ?? 0
        );
    }

    private function finalizeAttempt(Attempt $attempt): void
    {
        $attempt->loadMissing('answers');

        $allGraded = $attempt->answers->every(function (AttemptAnswer $answer) {
            return in_array($answer->grading_status, [
                GradingStatus::AUTO_GRADED,
                GradingStatus::MANUALLY_GRADED,
            ], true);
        });

        if (! $allGraded) {
            return;
        }

        $attempt->update([
            'score' => $attempt->answers->sum(fn (AttemptAnswer $answer) => (float) ($answer->marks_awarded ?? 0)),
        ]);
    }
}
