<?php
declare(strict_types=1);

namespace Adashe\Application\Admin;

use Adashe\Http\Exception\ApiException;

/**
 * Validates list query parameters (page, per_page, enum and date filters) and collects all errors
 * into one 422 (API-First PRD §3: "?page=1&per_page=20 (max 100)").
 */
final class ListQuery
{
    /** @var array<string,list<string>> */
    private array $errors = [];

    /** @param array<string,mixed> $q */
    public function __construct(private readonly array $q)
    {
    }

    /** @return array{0:int,1:int} page, per_page */
    public function page(int $maxPerPage = 100): array
    {
        $page = $this->int('page', 1, 1, 1_000_000);
        $per = $this->int('per_page', 20, 1, $maxPerPage);
        return [$page ?? 1, $per ?? 20];
    }

    public function int(string $key, ?int $default, int $min, int $max): ?int
    {
        $v = $this->q[$key] ?? null;
        if ($v === null || $v === '') {
            return $default;
        }
        if (!is_string($v) && !is_int($v) || !preg_match('/^\d{1,10}$/', (string) $v) || (int) $v < $min || (int) $v > $max) {
            $this->errors[$key][] = "The $key must be an integer between $min and $max.";
            return $default;
        }
        return (int) $v;
    }

    /** @param list<string> $allowed */
    public function enum(string $key, array $allowed): ?string
    {
        $v = $this->q[$key] ?? null;
        if ($v === null || $v === '') {
            return null;
        }
        $v = is_string($v) ? strtoupper(trim($v)) : '';
        $match = null;
        foreach ($allowed as $a) {
            if (strtoupper($a) === $v) {
                $match = $a;
            }
        }
        if ($match === null) {
            $this->errors[$key][] = "The $key must be one of: " . implode(', ', $allowed) . '.';
        }
        return $match;
    }

    public function string(string $key, int $max = 100): ?string
    {
        $v = $this->q[$key] ?? null;
        if ($v === null || $v === '') {
            return null;
        }
        if (!is_string($v) || mb_strlen(trim($v)) > $max) {
            $this->errors[$key][] = "The $key must be text of at most $max characters.";
            return null;
        }
        $v = trim($v);
        return $v === '' ? null : $v;
    }

    public function uuid(string $key): ?string
    {
        $v = $this->string($key, 36);
        if ($v !== null && !preg_match('/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/', $v)) {
            $this->errors[$key][] = "The $key must be a UUID.";
            return null;
        }
        return $v === null ? null : strtolower($v);
    }

    public function bool(string $key): ?bool
    {
        $v = $this->q[$key] ?? null;
        if ($v === null || $v === '') {
            return null;
        }
        $v = is_string($v) ? strtolower($v) : $v;
        if (in_array($v, ['1', 'true', 1, true], true)) {
            return true;
        }
        if (in_array($v, ['0', 'false', 0, false], true)) {
            return false;
        }
        $this->errors[$key][] = "The $key must be true or false.";
        return null;
    }

    /**
     * ISO date (YYYY-MM-DD) or date-time; $endOfDay turns a bare date into 23:59:59.999 (inclusive "to").
     * Returned in DB format (UTC).
     */
    public function date(string $key, bool $endOfDay = false): ?string
    {
        $v = $this->string($key, 40);
        if ($v === null) {
            return null;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
            $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $v, new \DateTimeZone('UTC'));
            if ($d === false || $d->format('Y-m-d') !== $v) {
                $this->errors[$key][] = "The $key must be a valid date (YYYY-MM-DD).";
                return null;
            }
            return $d->format('Y-m-d') . ($endOfDay ? ' 23:59:59.999' : ' 00:00:00.000');
        }
        try {
            $d = new \DateTimeImmutable($v);
        } catch (\Exception) {
            $this->errors[$key][] = "The $key must be a date (YYYY-MM-DD) or an ISO 8601 date-time.";
            return null;
        }
        return $d->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
    }

    public function check(): void
    {
        if ($this->errors !== []) {
            throw ApiException::validation($this->errors);
        }
    }

    /** @return array{page:int,per_page:int,total:int,total_pages:int} */
    public static function meta(int $page, int $perPage, int $total): array
    {
        return ['page' => $page, 'per_page' => $perPage, 'total' => $total, 'total_pages' => (int) ceil($total / $perPage)];
    }

    /** LIKE pattern with %, _ and \ escaped. */
    public static function like(string $term): string
    {
        return '%' . addcslashes($term, '%_\\') . '%';
    }
}
