<?php
declare(strict_types=1);

namespace Adashe\Infrastructure\Clock;

use DateTimeImmutable;
use DateTimeZone;

/** Formats / parses DATETIME(3) values. The DB session runs in UTC. */
final class DbTime
{
    public static function format(DateTimeImmutable $t): string
    {
        return $t->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
    }

    /** ISO-8601 with milliseconds and Z, as the API PRD examples use. */
    public static function iso(?string $dbValue): ?string
    {
        if ($dbValue === null) {
            return null;
        }
        return (new DateTimeImmutable($dbValue, new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.v\Z');
    }

    /** A DATETIME(3) value (stored in UTC) as an immutable UTC date. */
    public static function parse(string $dbValue): DateTimeImmutable
    {
        return new DateTimeImmutable($dbValue, new DateTimeZone('UTC'));
    }
}
