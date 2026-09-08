<?php

namespace App\Enums;

enum SmartGroupConditionOperatorEnum: string
{
    case EQUAL = '=';
    case NOT_EQUAL = '!=';
    case LESS_THAN = '<';
    case LESS_THAN_OR_EQUAL = '<=';
    case GREATER_THAN = '>';
    case GREATER_THAN_OR_EQUAL = '>=';

    public static function values(): array
    {
        return array_column(
            self::cases(),
            'value'
        );
    }
}