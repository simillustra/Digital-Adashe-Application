<?php
declare(strict_types=1);

namespace Adashe\Application\Admin;

use Adashe\Http\Exception\ApiException;

/**
 * Validates an admin JSON body field by field; all errors are reported together as one 422.
 * Only the named fields are ever read — nothing is mass-assigned.
 */
final class BodyInput
{
    /** @var array<string,list<string>> */
    private array $errors = [];

    /** @param array<string,mixed> $in */
    public function __construct(private readonly array $in)
    {
    }

    public function has(string $field): bool
    {
        return array_key_exists($field, $this->in);
    }

    public function string(string $field, bool $required, int $max, int $min = 1): ?string
    {
        $v = $this->in[$field] ?? null;
        if ($v === null || (is_string($v) && trim($v) === '')) {
            if ($required) {
                $this->errors[$field][] = "The $field field is required.";
            }
            return null;
        }
        if (!is_string($v)) {
            $this->errors[$field][] = "The $field must be text.";
            return null;
        }
        $v = trim($v);
        $len = mb_strlen($v);
        if ($len < $min || $len > $max) {
            $this->errors[$field][] = $min > 1 ? "The $field must be {$min}–$max characters." : "The $field may not be longer than $max characters.";
            return null;
        }
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $v)) {
            $this->errors[$field][] = "The $field contains invalid characters.";
            return null;
        }
        return $v;
    }

    /** @param list<string> $allowed */
    public function enum(string $field, bool $required, array $allowed): ?string
    {
        $v = $this->in[$field] ?? null;
        if ($v === null || $v === '') {
            if ($required) {
                $this->errors[$field][] = "The $field field is required.";
            }
            return null;
        }
        if (!is_string($v) || !in_array($v, $allowed, true)) {
            $this->errors[$field][] = "The $field must be one of: " . implode(', ', $allowed) . '.';
            return null;
        }
        return $v;
    }

    /** Money: a JSON number or numeric string, > $min (exclusive when $exclusiveMin), at most 2 decimals. Returned as "1234.50". */
    public function money(string $field, bool $required, float $min = 0.0, bool $exclusiveMin = true, float $max = 999999999999.99): ?string
    {
        $v = $this->in[$field] ?? null;
        if ($v === null || $v === '') {
            if ($required) {
                $this->errors[$field][] = "The $field field is required.";
            }
            return null;
        }
        $s = is_int($v) ? (string) $v : (is_float($v) ? rtrim(rtrim(sprintf('%.6F', $v), '0'), '.') : (is_string($v) ? trim($v) : ''));
        if (!preg_match('/^\d{1,13}(\.\d{1,2})?$/', $s)) {
            $this->errors[$field][] = "The $field must be a positive amount with at most 2 decimals.";
            return null;
        }
        $f = (float) $s;
        if (($exclusiveMin ? $f <= $min : $f < $min) || $f > $max) {
            $this->errors[$field][] = "The $field must be greater than " . number_format($min, 2, '.', '') . '.';
            return null;
        }
        return number_format($f, 2, '.', '');
    }

    public function int(string $field, bool $required, int $min, int $max): ?int
    {
        $v = $this->in[$field] ?? null;
        if ($v === null || $v === '') {
            if ($required) {
                $this->errors[$field][] = "The $field field is required.";
            }
            return null;
        }
        if (!is_int($v) && !(is_string($v) && preg_match('/^\d{1,10}$/', $v))) {
            $this->errors[$field][] = "The $field must be a whole number.";
            return null;
        }
        $v = (int) $v;
        if ($v < $min || $v > $max) {
            $this->errors[$field][] = "The $field must be between $min and $max.";
            return null;
        }
        return $v;
    }

    public function bool(string $field, bool $required): ?bool
    {
        $v = $this->in[$field] ?? null;
        if ($v === null) {
            if ($required) {
                $this->errors[$field][] = "The $field field is required.";
            }
            return null;
        }
        if (!is_bool($v)) {
            $this->errors[$field][] = "The $field must be true or false.";
            return null;
        }
        return $v;
    }

    public function email(string $field, bool $required): ?string
    {
        $v = $this->string($field, $required, 150);
        if ($v !== null && filter_var($v, FILTER_VALIDATE_EMAIL) === false) {
            $this->errors[$field][] = "The $field must be a valid email address.";
            return null;
        }
        return $v === null ? null : strtolower($v);
    }

    public function error(string $field, string $message): void
    {
        $this->errors[$field][] = $message;
    }

    public function check(): void
    {
        if ($this->errors !== []) {
            throw ApiException::validation($this->errors);
        }
    }

    /** 422 BUSINESS_RULE_VIOLATION (Detailed Endpoints PRD §1.4: "422 Business Rule"). */
    public static function rule(string $message, string $field = 'Status'): ApiException
    {
        return new ApiException(422, 'BUSINESS_RULE_VIOLATION', $message, [$field => [$message]]);
    }
}
