<?php

namespace App\Enums;

enum ResultReleaseStatusEnum: string
{
    case PENDING = 'pending';
    case RELEASED = 'released';

    public static function values(): array
    {
        return array_column(
            self::cases(),
            'value'
        );
    }
}