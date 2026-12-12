<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Declarative validation rule for one input field (see Validator).
 *
 *   Rule::string(1, 100)->required()
 *   Rule::int(1, 125)->default(1)
 *   Rule::enum(['a', 'b'])->normalize(fn ($v) => ...)
 */
final class Rule
{
    public string $type;
    public ?float $min = null;
    public ?float $max = null;
    public bool $required = false;
    public bool $nullable = false;
    public bool $hasDefault = false;
    public mixed $default = null;
    /** @var array<int, string>|null */
    public ?array $allowed = null;
    /** @var callable|null fn(mixed): mixed — runs before type checks; return null to signal "invalid" */
    public $normalizer = null;
    /** @var callable|null fn(mixed): ?string — extra check; returns an error message or null */
    public $check = null;
    public int $maxItems = 100;
    public ?string $keyPattern = null;

    private function __construct(string $type)
    {
        $this->type = $type;
    }

    public static function string(int $min = 0, int $max = 255): self
    {
        $rule = new self('string');
        $rule->min = $min;
        $rule->max = $max;
        return $rule;
    }

    public static function int(?int $min = null, ?int $max = null): self
    {
        $rule = new self('int');
        $rule->min = $min;
        $rule->max = $max;
        return $rule;
    }

    public static function number(?float $min = null, ?float $max = null): self
    {
        $rule = new self('number');
        $rule->min = $min;
        $rule->max = $max;
        return $rule;
    }

    public static function bool(): self
    {
        return new self('bool');
    }

    /**
     * @param array<int, string> $allowed
     */
    public static function enum(array $allowed): self
    {
        $rule = new self('enum');
        $rule->allowed = array_values($allowed);
        return $rule;
    }

    /**
     * A JSON list (sequential array). Items are validated by the caller.
     */
    public static function list(int $maxItems = 100): self
    {
        $rule = new self('list');
        $rule->maxItems = $maxItems;
        return $rule;
    }

    /**
     * A JSON object of scalar values, e.g. equipment stats {"firepower": 45}.
     */
    public static function map(int $maxItems = 50, string $keyPattern = '/^[\p{L}\p{N} _().%+\/-]{1,40}$/u'): self
    {
        $rule = new self('map');
        $rule->maxItems = $maxItems;
        $rule->keyPattern = $keyPattern;
        return $rule;
    }

    public function required(): self
    {
        $this->required = true;
        return $this;
    }

    public function nullable(): self
    {
        $this->nullable = true;
        return $this;
    }

    public function default(mixed $value): self
    {
        $this->hasDefault = true;
        $this->default = $value;
        return $this;
    }

    public function normalize(callable $normalizer): self
    {
        $this->normalizer = $normalizer;
        return $this;
    }

    public function check(callable $check): self
    {
        $this->check = $check;
        return $this;
    }
}
