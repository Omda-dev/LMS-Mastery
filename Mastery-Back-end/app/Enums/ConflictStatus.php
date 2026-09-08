<?php

namespace App\Enums;

enum ConflictStatus: string
{
    case UNRESOLVED = 'unresolved';
    case RESOLVED = 'resolved';
    case SKIPPED = 'skipped';

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}