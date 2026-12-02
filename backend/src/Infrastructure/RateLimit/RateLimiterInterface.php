<?php
declare(strict_types=1);

namespace Adashe\Infrastructure\RateLimit;

interface RateLimiterInterface
{
    /** Count one hit against $key; allowed=false once more than $limit hits fall in the window. */
    public function hit(string $key, int $limit, int $windowSeconds): RateLimitResult;
}
