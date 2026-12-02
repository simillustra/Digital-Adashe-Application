<?php
declare(strict_types=1);

namespace Adashe\Infrastructure\RateLimit;

use PDO;
use Psr\Clock\ClockInterface;

/**
 * Fixed-window counter in MySQL (table rate_limit). One atomic upsert per hit,
 * so concurrent requests cannot both slip under the limit. Keys are stored as
 * SHA-256 digests — no raw IPs or phone numbers at rest.
 */
final class DatabaseRateLimiter implements RateLimiterInterface
{
    public function __construct(private readonly PDO $pdo, private readonly ClockInterface $clock)
    {
    }

    public function hit(string $key, int $limit, int $windowSeconds): RateLimitResult
    {
        $now = $this->clock->now()->getTimestamp();
        $windowStartTs = intdiv($now, $windowSeconds) * $windowSeconds;
        $windowStart = gmdate('Y-m-d H:i:s', $windowStartTs);
        $bucket = hash('sha256', $key);

        // Hits is evaluated before WindowStart is overwritten (left-to-right).
        $this->pdo->prepare(
            'INSERT INTO rate_limit (BucketKey, WindowStart, Hits) VALUES (?, ?, 1)
             ON DUPLICATE KEY UPDATE
                 Hits = IF(WindowStart = VALUES(WindowStart), Hits + 1, 1),
                 WindowStart = VALUES(WindowStart)'
        )->execute([$bucket, $windowStart]);

        $q = $this->pdo->prepare('SELECT Hits FROM rate_limit WHERE BucketKey = ?');
        $q->execute([$bucket]);
        $hits = (int) $q->fetchColumn();

        if (random_int(1, 200) === 1) {   // occasional housekeeping
            $this->pdo->prepare('DELETE FROM rate_limit WHERE WindowStart < ?')
                ->execute([gmdate('Y-m-d H:i:s', $now - 86400)]);
        }

        $retryAfter = $windowStartTs + $windowSeconds - $now;
        return new RateLimitResult($hits <= $limit, $hits, $retryAfter);
    }
}
