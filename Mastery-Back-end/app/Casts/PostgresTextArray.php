<?php

namespace App\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class PostgresTextArray implements CastsAttributes
{
    /**
     * @param  array<string, mixed>  $attributes
     * @return list<string>|null
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?array
    {
        return $this->normalize($value);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        $items = $this->normalize($value);

        if ($items === null) {
            return null;
        }

        if (DB::getDriverName() !== 'pgsql') {
            return json_encode(array_values($items), JSON_UNESCAPED_UNICODE);
        }

        return $this->toPostgresArray($items);
    }

    /**
     * @return list<string>|null
     */
    private function normalize(mixed $value): ?array
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_string($value)) {
            $decoded = json_decode($value, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                $value = $decoded;
            } elseif (str_starts_with(trim($value), '{') && str_ends_with(trim($value), '}')) {
                $value = $this->parsePostgresArray($value);
            } else {
                $value = [$value];
            }
        }

        if (! is_array($value)) {
            return [(string) $value];
        }

        $items = [];
        foreach ($value as $item) {
            if ($item === null || $item === '') {
                continue;
            }

            $items[] = is_scalar($item) ? (string) $item : json_encode($item, JSON_UNESCAPED_UNICODE);
        }

        return $items;
    }

    /**
     * @param  list<string>  $items
     */
    private function toPostgresArray(array $items): string
    {
        $escaped = array_map(function (string $item): string {
            return '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $item).'"';
        }, $items);

        return '{'.implode(',', $escaped).'}';
    }

    /**
     * @return list<string>
     */
    private function parsePostgresArray(string $value): array
    {
        $trimmed = trim($value);

        if ($trimmed === '{}' || $trimmed === '') {
            return [];
        }

        $inner = substr($trimmed, 1, -1);

        if ($inner === '') {
            return [];
        }

        return array_map(
            static fn (string $item): string => stripcslashes($item),
            str_getcsv($inner, ',', '"', '\\')
        );
    }
}
