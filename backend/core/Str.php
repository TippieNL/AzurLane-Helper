<?php

declare(strict_types=1);

namespace App\Core;

/**
 * UTF-8 string helpers that work with or without the mbstring extension.
 */
final class Str
{
    public static function length(string $value): int
    {
        if (function_exists('mb_strlen')) {
            return mb_strlen($value, 'UTF-8');
        }
        return (int) preg_match_all('/./us', $value);
    }

    public static function lower(string $value): string
    {
        return function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
    }

    public static function isUtf8(string $value): bool
    {
        if (function_exists('mb_check_encoding')) {
            return mb_check_encoding($value, 'UTF-8');
        }
        return preg_match('//u', $value) === 1;
    }

    /**
     * Converts Windows-1252/Latin-1 text (typical for Excel CSV exports) to UTF-8.
     */
    public static function toUtf8(string $value): string
    {
        if (self::isUtf8($value)) {
            return $value;
        }
        if (function_exists('mb_convert_encoding')) {
            return (string) mb_convert_encoding($value, 'UTF-8', 'Windows-1252');
        }
        if (function_exists('iconv')) {
            $converted = iconv('Windows-1252', 'UTF-8//TRANSLIT', $value);
            if ($converted !== false) {
                return $converted;
            }
        }
        return (string) preg_replace('/[\x80-\xFF]/', '?', $value);
    }

    /**
     * Trims, removes control characters and collapses runs of whitespace.
     */
    public static function clean(string $value): string
    {
        $value = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value);
        $value = (string) preg_replace('/\s+/u', ' ', $value);
        return trim($value);
    }

    /**
     * Truncates to at most $max characters without splitting a UTF-8 sequence.
     */
    public static function limit(string $value, int $max): string
    {
        if (self::length($value) <= $max) {
            return $value;
        }
        if (function_exists('mb_substr')) {
            return mb_substr($value, 0, $max, 'UTF-8');
        }
        preg_match('/^.{0,' . $max . '}/us', $value, $m);
        return $m[0] ?? '';
    }

    /**
     * Case-insensitive comparison key (lowercase, trimmed, whitespace collapsed).
     */
    public static function key(string $value): string
    {
        return self::lower(self::clean($value));
    }

    /**
     * Converts php.ini sizes ("8M", "512K", "1G") to bytes.
     */
    public static function iniBytes(string $value): int
    {
        $value = trim($value);
        if ($value === '') {
            return 0;
        }
        $unit = strtolower($value[strlen($value) - 1]);
        $number = (int) $value;
        switch ($unit) {
            case 'g':
                return $number * 1024 * 1024 * 1024;
            case 'm':
                return $number * 1024 * 1024;
            case 'k':
                return $number * 1024;
            default:
                return $number;
        }
    }
}
