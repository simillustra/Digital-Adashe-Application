<?php
declare(strict_types=1);

namespace Adashe\Infrastructure\RateLimit;

use Psr\Clock\ClockInterface;

/** Same algorithm as DatabaseRateLimiter, in memory (unit tests / single process). */
final class InMemoryRateLimiter implements RateLimiterInterface
{
    /** @var array<string,array{int,int}> key => [windowStart, hits] */
    private array $buckets = [];

    public function __construct(private readonly ClockInterface $clock)
    {
    }

    public function hit(string $key, int $limit, int $windowSeconds): RateLimitResult
    {
        $now = $this->clock->now()->getTimestamp();
        $windowStart = intdiv($now, $windowSeconds) * $windowSeconds;
        [$start, $hits] = $this->buckets[$key] ?? [$windowStart, 0];
        $hits = $start === $windowStart ? $hits + 1 : 1;
        $this->buckets[$key] = [$windowStart, $hits];
        return new RateLimitResult($hits <= $limit, $hits, $windowStart + $windowSeconds - $now);
    }
}
