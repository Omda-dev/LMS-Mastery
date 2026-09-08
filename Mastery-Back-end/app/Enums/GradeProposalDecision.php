<?php

namespace App\Enums;

enum GradeProposalDecision: string
{
    case ACCEPTED = 'accepted';
    case ADJUSTED = 'adjusted';
    case REJECTED = 'rejected';

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}