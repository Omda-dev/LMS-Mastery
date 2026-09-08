<?php

namespace App\Enums;

enum GradingStatus: string
{
    case PENDING = 'pending';
    case AUTO_GRADED = 'auto_graded';
    case REVIEW_REQUIRED = 'review_required';
    case MANUALLY_GRADED = 'manually_graded';

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}