<?php

namespace App\Enums;

enum ResultReleaseModeEnum: string
{
    case IMMEDIATE = 'immediate';
    case SCHEDULED = 'scheduled';
    case MANUAL_APPROVAL = 'manual_approval';

    public static function values(): array
    {
        return array_column(
            self::cases(),
            'value'
        );
    }
}