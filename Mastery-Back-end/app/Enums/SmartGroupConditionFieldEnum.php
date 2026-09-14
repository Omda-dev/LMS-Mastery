<?php

namespace App\Enums;

enum SmartGroupConditionFieldEnum: string
{
    case TOPIC_MASTERY = 'topic_mastery';
    case MASTERY = 'mastery';
    case MASTERY_BAND = 'mastery_band';
    case LAST_ACTIVITY_AT = 'last_activity_at';
    case ATTEMPT_COUNT = 'attempt_count';
    case LAST_SCORE = 'last_score';

    public static function values(): array
    {
        return array_column(
            self::cases(),
            'value'
        );
    }
}