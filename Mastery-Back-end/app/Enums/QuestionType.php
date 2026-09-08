<?php

namespace App\Enums;

enum QuestionType: string
{
    case SINGLE_CHOICE = 'single_choice';
    case MULTIPLE_RESPONSE = 'multiple_response';
    case TRUE_FALSE = 'true_false';
    case NUMERIC = 'numeric';
    case SHORT_ANSWER = 'short_answer';
    case OPEN_RESPONSE = 'open_response';
    case CODE = 'code';

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}