<?php

namespace App\Enums;

enum InstructorSessionStatus: string
{
    case NOT_STARTED = 'not_started';
    case IN_PROGRESS = 'in_progress';
    case ENDED = 'ended';

    public function isEnded(): bool
    {
        return $this === self::ENDED;
    }
}
