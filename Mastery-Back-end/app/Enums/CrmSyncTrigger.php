<?php

namespace App\Enums;

enum CrmSyncTrigger: string
{
    case SCHEDULED = 'scheduled';
    case MANUAL = 'manual';
    case WEBHOOK = 'webhook';
    case RETRY = 'retry';

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}