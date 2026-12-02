<?php
declare(strict_types=1);

namespace Adashe\Tests\Unit\Infrastructure;

use Adashe\Infrastructure\Clock\FrozenClock;
use Adashe\Infrastructure\Config\Config;
use Adashe\Infrastructure\RateLimit\InMemoryRateLimiter;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class RateLimiterAndConfigTest extends TestCase
{
    public function testFixedWindowAllowsLimitThenBlocksUntilNextWindow(): void
    {
        $clock = new FrozenClock(new \DateTimeImmutable('2026-12-02 10:00:00 UTC'));
        $limiter = new InMemoryRateLimiter($clock);
        for ($i = 1; $i <= 10; $i++) {
            $this->assertTrue($limiter->hit('k', 10, 60)->allowed, "hit $i");
        }
        $blocked = $limiter->hit('k', 10, 60);
        $this->assertFalse($blocked->allowed);
        $this->assertSame(60, $blocked->retryAfterSeconds);
        $this->assertTrue($limiter->hit('other', 10, 60)->allowed);

        $clock->advance('+60 seconds');
        $this->assertTrue($limiter->hit('k', 10, 60)->allowed);
    }

    public function testConfigRefusesShortJwtSecret(): void
    {
        $this->expectException(RuntimeException::class);
        Config::fromArray(['JWT_SECRET' => 'short']);
    }

    public function testConfigRefusesPlaceholderSecretInProduction(): void
    {
        $placeholder = 'change-me-to-a-long-random-string-0123456789';
        $this->assertSame($placeholder, Config::fromArray(['APP_ENV' => 'local', 'JWT_SECRET' => $placeholder])->string('JWT_SECRET'));
        $this->expectException(RuntimeException::class);
        Config::fromArray(['APP_ENV' => 'production', 'JWT_SECRET' => $placeholder]);
    }

    public function testMissingRequiredValueThrowsAndOptionalAllowsEmpty(): void
    {
        $c = Config::fromArray(['DB_PASSWORD' => '']);
        $this->assertSame('', $c->optional('DB_PASSWORD'));
        $this->expectException(RuntimeException::class);
        $c->string('JWT_SECRET');
    }
}
