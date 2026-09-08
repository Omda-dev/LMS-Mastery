<?php

namespace App\Enums;

enum QuestionStatus: string
{
    case DRAFT = 'draft';
    case REVIEW = 'review';
    case IN_REVIEW = 'in_review';
    case APPROVED = 'approved';
    case REJECTED = 'rejected';
    case ARCHIVED = 'archived';
    case RETIRED = 'retired';
    case PRACTICE = 'practice';

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
