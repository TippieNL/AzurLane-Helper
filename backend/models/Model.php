<?php

declare(strict_types=1);

namespace App\Models;

/**
 * Shared conversion helpers for models hydrated from database rows.
 */
abstract class Model
{
    /**
     * MySQL DATETIME (stored in UTC) -> ISO-8601 "2026-01-31T12:00:00Z".
     */
    public static function iso(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $time = strtotime((string) $value . ' UTC');
        return $time === false ? null : gmdate('Y-m-d\TH:i:s\Z', $time);
    }

    public static function nullableInt(mixed $value): ?int
    {
        return $value === null ? null : (int) $value;
    }

    public static function nullableBool(mixed $value): ?bool
    {
        return $value === null ? null : (bool) $value;
    }

    public static function nullableFloat(mixed $value): ?float
    {
        return $value === null ? null : (float) $value;
    }

    /**
     * @return array<mixed>|null
     */
    public static function decodeJson(mixed $value): ?array
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_array($value)) {
            return $value;
        }
        $decoded = json_decode((string) $value, true);
        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @return array<string, mixed>
     */
    abstract public function toArray(): array;
}
