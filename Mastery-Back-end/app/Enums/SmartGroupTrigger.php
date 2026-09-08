<?php

namespace App\Enums;

enum SmartGroupTrigger: string
{
    case DAILY = 'daily';
    case SCHEDULED = 'scheduled';
    case MASTERY_CHANGED = 'mastery_changed';
    case MANUAL = 'manual';
    case APPROVAL = 'approval';

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}