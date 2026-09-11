<?php

namespace App\Enums;

enum StudentSessionStatus: string
{
    case AVAILABLE = 'available';
    case IN_PROGRESS = 'in_progress';
    case COMPLETED = 'completed';

    public function isCompleted(): bool
    {
        return $this === self::COMPLETED;
    }
}
