<?php

namespace App\Services;

use App\Models\PlatformSetting;

/** Reads system-admin settings at request time so changes apply immediately. */
class PlatformSettings
{
    public function value(string $key, mixed $default = null): mixed
    {
        return PlatformSetting::query()->find($key)?->value ?? $default;
    }

    public function enabled(string $key, bool $default = true): bool
    {
        return filter_var($this->value($key, $default), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $default;
    }

    public function integer(string $key, int $default, int $minimum, int $maximum): int
    {
        $value = filter_var($this->value($key, $default), FILTER_VALIDATE_INT);

        return is_int($value) ? min($maximum, max($minimum, $value)) : $default;
    }
}
