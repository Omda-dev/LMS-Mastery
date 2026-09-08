<?php

namespace App\Support;

/**
 * Produces a stable fingerprint for a Smart Group rule definition so duplicate
 * proposals (same logic, regardless of key or condition ordering) can be detected.
 */
class SmartGroupSignature
{
    public static function for(array $definition): string
    {
        return md5((string) json_encode(self::normalize($definition)));
    }

    private static function normalize(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $normalized = array_map([self::class, 'normalize'], $value);

        if (array_is_list($normalized)) {
            usort($normalized, static fn ($a, $b) => json_encode($a) <=> json_encode($b));

            return $normalized;
        }

        ksort($normalized);

        return $normalized;
    }
}
