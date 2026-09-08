<?php

namespace App\Enums;

enum AssessmentType: string
{
    case DIAGNOSTIC = 'diagnostic';
    case PRACTICE = 'practice';
    case GRADED = 'graded';
    case DIAGNOSTIC_PLACEMENT = 'diagnostic_placement';
    case PRACTICE_QUIZ = 'practice_quiz';
    case SESSION_QUIZ = 'session_quiz';
    case COURSE_EXAM = 'course_exam';
    case DIPLOMA_FINAL_EXAM = 'diploma_final_exam';

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    public function isGraded(): bool
    {
        return in_array($this, [
            self::GRADED,
            self::SESSION_QUIZ,
            self::COURSE_EXAM,
            self::DIPLOMA_FINAL_EXAM,
        ], true);
    }
}
