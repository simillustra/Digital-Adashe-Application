<?php
declare(strict_types=1);

namespace Adashe\Infrastructure\RateLimit;

final class RateLimitResult
{
    public function __construct(
        public readonly bool $allowed,
        public readonly int $hits,
        public readonly int $retryAfterSeconds,
    ) {
    }
}
