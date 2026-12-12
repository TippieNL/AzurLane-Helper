<?php

declare(strict_types=1);

namespace App\Core;

use App\Core\Exceptions\ValidationException;

/**
 * Validates and normalises input against a map of field => Rule.
 *
 * - Unknown fields are ignored (only declared fields are returned).
 * - Values are coerced from JSON/CSV representations ("12" -> 12, "yes" -> true).
 * - In partial mode (updates) absent fields are skipped instead of defaulted.
 */
final class Validator
{
    private const TRUE_VALUES = ['1', 'true', 'yes', 'y', 'on', 'x', '✓', 'owned', 'obtained'];
    private const FALSE_VALUES = ['0', 'false', 'no', 'n', 'off', '-', 'not owned'];

    /**
     * @param array<mixed> $input
     * @param array<string, Rule> $rules
     * @return array<string, mixed>
     * @throws ValidationException
     */
    public static function validate(array $input, array $rules, bool $partial = false): array
    {
        $clean = [];
        $errors = [];

        foreach ($rules as $field => $rule) {
            $present = array_key_exists($field, $input);
            $value = $present ? $input[$field] : null;

            // Empty strings (common in CSV/form data) mean "not provided" for non-text fields.
            if ($present && is_string($value) && trim($value) === '' && $rule->type !== 'string') {
                $present = false;
                $value = null;
            }

            if (!$present) {
                if ($partial) {
                    continue;
                }
                if ($rule->required) {
                    $errors[$field][] = 'is required';
                    continue;
                }
                if ($rule->hasDefault) {
                    $clean[$field] = $rule->default;
                }
                continue;
            }

            if ($value === null) {
                if ($rule->nullable) {
                    $clean[$field] = null;
                } elseif ($rule->required) {
                    $errors[$field][] = 'is required';
                } elseif ($rule->hasDefault && !$partial) {
                    $clean[$field] = $rule->default;
                } else {
                    $errors[$field][] = 'must not be null';
                }
                continue;
            }

            $result = self::coerce($value, $rule);
            if ($result['error'] !== null) {
                $errors[$field][] = $result['error'];
                continue;
            }

            $value = $result['value'];
            if ($rule->type === 'string' && $value === '' && $rule->nullable) {
                $value = null;
            }
            if ($rule->check !== null && $value !== null) {
                $message = ($rule->check)($value);
                if (is_string($message)) {
                    $errors[$field][] = $message;
                    continue;
                }
            }
            $clean[$field] = $value;
        }

        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        return $clean;
    }

    /**
     * @return array{value: mixed, error: ?string}
     */
    private static function coerce(mixed $value, Rule $rule): array
    {
        if ($rule->normalizer !== null) {
            $normalized = ($rule->normalizer)($value);
            if ($normalized === null) {
                return ['value' => null, 'error' => self::invalidMessage($rule)];
            }
            $value = $normalized;
        }

        switch ($rule->type) {
            case 'string':
                if (!is_string($value) && !is_int($value) && !is_float($value)) {
                    return ['value' => null, 'error' => 'must be a string'];
                }
                $value = (string) $value;
                if (!Str::isUtf8($value)) {
                    return ['value' => null, 'error' => 'must be valid UTF-8 text'];
                }
                $value = Str::clean($value);
                $length = Str::length($value);
                if ($rule->min !== null && $length < $rule->min) {
                    return ['value' => null, 'error' => $rule->min <= 1 ? 'must not be empty' : sprintf('must be at least %d characters', (int) $rule->min)];
                }
                if ($rule->max !== null && $length > $rule->max) {
                    return ['value' => null, 'error' => sprintf('must be at most %d characters', (int) $rule->max)];
                }
                return ['value' => $value, 'error' => null];

            case 'int':
                $int = self::toInt($value);
                if ($int === null) {
                    return ['value' => null, 'error' => self::rangeMessage('an integer', $rule)];
                }
                if (($rule->min !== null && $int < $rule->min) || ($rule->max !== null && $int > $rule->max)) {
                    return ['value' => null, 'error' => self::rangeMessage('an integer', $rule)];
                }
                return ['value' => $int, 'error' => null];

            case 'number':
                if (is_string($value)) {
                    $value = str_replace(',', '.', trim($value));
                }
                if (!is_numeric($value) || is_bool($value)) {
                    return ['value' => null, 'error' => self::rangeMessage('a number', $rule)];
                }
                $number = (float) $value;
                if (($rule->min !== null && $number < $rule->min) || ($rule->max !== null && $number > $rule->max)) {
                    return ['value' => null, 'error' => self::rangeMessage('a number', $rule)];
                }
                return ['value' => $number, 'error' => null];

            case 'bool':
                $bool = self::toBool($value);
                if ($bool === null) {
                    return ['value' => null, 'error' => 'must be true or false'];
                }
                return ['value' => $bool, 'error' => null];

            case 'enum':
                if (!is_string($value) || !in_array($value, (array) $rule->allowed, true)) {
                    return ['value' => null, 'error' => self::invalidMessage($rule)];
                }
                return ['value' => $value, 'error' => null];

            case 'list':
                if (!is_array($value) || ($value !== [] && array_keys($value) !== range(0, count($value) - 1))) {
                    return ['value' => null, 'error' => 'must be a list'];
                }
                if (count($value) > $rule->maxItems) {
                    return ['value' => null, 'error' => sprintf('must contain at most %d items', $rule->maxItems)];
                }
                return ['value' => $value, 'error' => null];

            case 'map':
                if (!is_array($value) || ($value !== [] && array_keys($value) === range(0, count($value) - 1))) {
                    return ['value' => null, 'error' => 'must be an object of name/value pairs'];
                }
                if (count($value) > $rule->maxItems) {
                    return ['value' => null, 'error' => sprintf('must contain at most %d entries', $rule->maxItems)];
                }
                $map = [];
                foreach ($value as $key => $item) {
                    $key = Str::clean((string) $key);
                    if ($rule->keyPattern !== null && !preg_match($rule->keyPattern, $key)) {
                        return ['value' => null, 'error' => sprintf('contains an invalid key "%s"', substr($key, 0, 40))];
                    }
                    if (is_string($item)) {
                        $item = Str::clean($item);
                        if (Str::length($item) > 100) {
                            return ['value' => null, 'error' => sprintf('value of "%s" is too long (max 100 characters)', $key)];
                        }
                    } elseif (!is_int($item) && !is_float($item) && !is_bool($item) && $item !== null) {
                        return ['value' => null, 'error' => sprintf('value of "%s" must be a number, text or boolean', $key)];
                    }
                    $map[$key] = $item;
                }
                return ['value' => $map, 'error' => null];
        }

        return ['value' => null, 'error' => 'has an unsupported type'];
    }

    public static function toInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_float($value) && floor($value) === $value && abs($value) < PHP_INT_MAX) {
            return (int) $value;
        }
        if (is_string($value)) {
            $value = trim($value);
            if (preg_match('/^[+-]?\d{1,18}$/', $value)) {
                return (int) $value;
            }
            if (preg_match('/^[+-]?\d{1,18}\.0+$/', $value)) {
                return (int) $value;
            }
        }
        return null;
    }

    public static function toBool(mixed $value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if ($value === 1 || $value === 0) {
            return $value === 1;
        }
        if (is_string($value)) {
            $normalized = Str::lower(trim($value));
            if (in_array($normalized, self::TRUE_VALUES, true)) {
                return true;
            }
            if (in_array($normalized, self::FALSE_VALUES, true)) {
                return false;
            }
        }
        return null;
    }

    private static function rangeMessage(string $kind, Rule $rule): string
    {
        $fmt = static fn (float $n): string => floor($n) === $n ? (string) (int) $n : (string) $n;
        if ($rule->min !== null && $rule->max !== null) {
            return sprintf('must be %s between %s and %s', $kind, $fmt($rule->min), $fmt($rule->max));
        }
        if ($rule->min !== null) {
            return sprintf('must be %s of at least %s', $kind, $fmt($rule->min));
        }
        if ($rule->max !== null) {
            return sprintf('must be %s of at most %s', $kind, $fmt($rule->max));
        }
        return 'must be ' . $kind;
    }

    private static function invalidMessage(Rule $rule): string
    {
        if ($rule->allowed === null || $rule->allowed === []) {
            return 'has an invalid value';
        }
        $allowed = $rule->allowed;
        $suffix = '';
        if (count($allowed) > 20) {
            $allowed = array_slice($allowed, 0, 20);
            $suffix = ', ...';
        }
        return 'must be one of: ' . implode(', ', $allowed) . $suffix;
    }
}
