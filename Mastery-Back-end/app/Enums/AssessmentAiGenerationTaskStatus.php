<?php

namespace App\Enums;

enum AssessmentAiGenerationTaskStatus: string
{
    case QUEUED = 'queued';
    case RUNNING = 'running';
    case WAITING_FOR_QUOTA = 'waiting_for_quota';
    case COMPLETED = 'completed';
    case FAILED = 'failed';
    case CANCELLED = 'cancelled';

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /** Statuses the "one active task per assessment" guard treats as active. */
    public static function activeValues(): array
    {
        return [self::QUEUED->value, self::RUNNING->value, self::WAITING_FOR_QUOTA->value];
    }

    public function isActive(): bool
    {
        return in_array($this, [self::QUEUED, self::RUNNING, self::WAITING_FOR_QUOTA], true);
    }
}
