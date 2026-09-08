<?php

namespace App\Enums;

enum RoleEnum: string
{
    case STUDENT = 'students';
    case INSTRUCTOR = 'instructor';
    case CONTENT_REVIEWER = 'content reviewer';
    case ACADEMIC_ADMINISTRATOR = 'Academic Administrator';
    case SYSTEM_ADMINISTRATOR = 'System Administrator';

    public const ADMINISTRATOR = self::SYSTEM_ADMINISTRATOR;

    public static function values(): array
    {
        return array_values(array_map(
            fn (self $role) => $role->value,
            self::cases()
        ));
    }

    public static function defaultRole(): self
    {
        return self::STUDENT;
    }
}
