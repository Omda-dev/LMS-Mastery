<?php

namespace App\Enums;

enum GradeProposalStatus: string
{
    case PENDING = 'pending';
    case ACCEPTED = 'accepted';
    case ADJUSTED = 'adjusted';
    case REJECTED = 'rejected';
    case WITHHELD = 'withheld';

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}