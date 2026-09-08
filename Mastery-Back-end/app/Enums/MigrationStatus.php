<?php

namespace App\Enums;

enum MigrationStatus: string
{
    case PENDING = 'pending';
    case DRY_RUN = 'dry_run';
    case RUNNING = 'running';
    case COMPLETED = 'completed';
    case FAILED = 'failed';
    case ROLLED_BACK = 'rolled_back';

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}