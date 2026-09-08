<?php

namespace App\Enums\Enums;

enum MasteryBandEnum: string
{
    case NOT_STARTED = 'not_started';
    case INSUFFICIENT_DATA = 'insufficient_data';
    case WEAK = 'weak';
    case DEVELOPING = 'developing';
    case STRONG = 'strong';

    public static function values(): array
    {
        return array_map(
            fn (self $band) => $band->value,
            self::cases()
        );
    }
}
