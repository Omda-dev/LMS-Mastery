<?php

namespace App\Enums;

enum SmartGroupLogicalOperatorEnum: string
{
    case AND = 'AND';
    case OR = 'OR';

    public static function values(): array
    {
        return array_column(
            self::cases(),
            'value'
        );
    }
}