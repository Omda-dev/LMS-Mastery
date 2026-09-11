<?php

namespace App\Enums;

enum QuestionReviewAction: string
{
    case SUBMITTED = 'submitted';
    case APPROVED = 'approved';
    case REJECTED = 'rejected';
    case CHANGES_REQUESTED = 'changes_requested';
    // Phase QB-UX-1/2: durable retirement history (QuestionAuditLogger).
    case RETIRED = 'retired';

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}