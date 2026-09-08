<?php

namespace App\Enums;

enum GroupType: string
{
    case STATIC = 'static';
    case SMART = 'smart';

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}