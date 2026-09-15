<?php

namespace App\Enums;

enum DailyPlanItemStatus: string
{
    case PENDING = 'pending';
    case COMPLETED = 'completed';
    case SKIPPED = 'skipped';
    case SHIFTED = 'shifted';

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    public function isCompleted(): bool
    {
        return $this === self::COMPLETED;
    }

    public function isPending(): bool
    {
        return $this === self::PENDING;
    }

    public function isSkipped(): bool
    {
        return $this === self::SKIPPED;
    }

    public function isShifted(): bool
    {
        return $this === self::SHIFTED;
    }
}
