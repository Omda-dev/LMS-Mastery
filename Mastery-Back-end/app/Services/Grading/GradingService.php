<?php

namespace App\Services\Grading;

use App\Models\Attempt;
use App\Models\AttemptAnswer;
use App\Models\Question;
use RuntimeException;
use App\Enums\GradingSource;
use App\Enums\GradingStatus;
use App\Enums\QuestionType;

class GradingService
{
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
            case QuestionType::CODE:
                $this->markForReview($answer);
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
        $answer->update([
            'marks_awarded' => abs($correct - $selected) < 0.0001 ? $this->marks($answer) : 0,
            'grading_status' => GradingStatus::AUTO_GRADED,
            'grading_source' => GradingSource::AUTOMATIC,
            'graded_at' => now(),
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
        if ($answer->questionVersion?->type instanceof QuestionType) {
            return $answer->questionVersion->type;
        }

        $type = $answer->assessmentFormQuestion?->question_snapshot['type'] ?? null;

        return is_string($type) ? QuestionType::tryFrom($type) : null;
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
            'result_status' => 'graded',
            'graded_at' => now(),
        ]);
    }
}
