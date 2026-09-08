<?php

namespace App\Enums;

enum AttemptState: string
{
    case IN_PROGRESS = 'in_progress';
    case SUBMITTED = 'submitted';
    case AUTO_SUBMITTED = 'auto_submitted';
    case GRADED = 'graded';
    case EXPIRED = 'expired';
    case ABANDONED = 'abandoned';
    case CANCELLED = 'cancelled';

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
