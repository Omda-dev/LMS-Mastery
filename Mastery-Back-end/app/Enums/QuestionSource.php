<?php

namespace App\Enums;

enum QuestionSource: string
{
    case HUMAN = 'human';
    case AI = 'ai';
    case HUMAN_AUTHORED = 'human_authored';
    case AI_GENERATED = 'ai_generated';

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
