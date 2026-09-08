<?php

namespace App\Enums;

enum GradeSourceEnum: string
{
    case AUTOMATIC = 'automatic';
    case AI_PROPOSED_HUMAN_ACCEPTED = 'ai_proposed_human_accepted';
    case HUMAN_ADJUSTED = 'human_adjusted';
    case MANUAL = 'manual';

    public static function values(): array
    {
        return array_column(
            self::cases(),
            'value'
        );
    }
}