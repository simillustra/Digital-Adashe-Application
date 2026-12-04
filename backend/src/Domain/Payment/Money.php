<?php
declare(strict_types=1);

namespace Adashe\Domain\Payment;

use InvalidArgumentException;

/**
 * Exact NGN arithmetic on 2-decimal strings via integer kobo. No floats ever touch a money value here.
 */
final class Money
{
    public static function toMinor(string|int|float $amount): int
    {
        $s = is_string($amount) ? trim($amount) : (is_int($amount) ? (string) $amount : sprintf('%.2F', $amount));
        if (!preg_match('/^(-?)(\d+)(?:\.(\d{1,2}))?$/', $s, $m)) {
            throw new InvalidArgumentException("Not a money amount: $s");
        }
        $minor = (int) $m[2] * 100 + (int) str_pad($m[3] ?? '0', 2, '0');
        return $m[1] === '-' ? -$minor : $minor;
    }

    public static function fromMinor(int $minor): string
    {
        $sign = $minor < 0 ? '-' : '';
        $minor = abs($minor);
        return sprintf('%s%d.%02d', $sign, intdiv($minor, 100), $minor % 100);
    }

    /** $percent of $base, rounded half-up to the kobo. $percent is a decimal string such as "1.5". */
    public static function percentOf(string $base, string $percent): string
    {
        if (!preg_match('/^\d{1,3}(?:\.\d{1,4})?$/', $percent)) {
            throw new InvalidArgumentException("Not a percentage: $percent");
        }
        [$int, $frac] = array_pad(explode('.', $percent), 2, '');
        $pctTenThousandths = (int) $int * 10000 + (int) str_pad($frac, 4, '0');   // 1.5% -> 15000
        $num = self::toMinor($base) * $pctTenThousandths;                          // kobo * pct * 10^4
        $den = 100 * 10000;
        return self::fromMinor(intdiv($num + intdiv($den, 2), $den));
    }

    public static function add(string ...$amounts): string
    {
        return self::fromMinor(array_sum(array_map([self::class, 'toMinor'], $amounts)));
    }
}
