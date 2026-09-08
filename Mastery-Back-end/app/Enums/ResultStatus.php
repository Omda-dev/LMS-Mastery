<?php

namespace App\Enums;

enum ResultStatus: string
{
    case AWAITING_GRADING = 'awaiting_grading';
    case GRADED = 'graded';
    case AWAITING_RELEASE = 'awaiting_release';
    case RELEASED = 'released';

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}