<?php
declare(strict_types=1);

namespace Adashe\Tests\Integration\Phase9;

use Adashe\Infrastructure\RateLimit\DatabaseRateLimiter;
use Adashe\Tests\Support\AdminFixtures;
use Adashe\Tests\Support\ApiTestCase;
use Adashe\Tests\Support\Phase9Evidence;

/**
 * Phase 9 deliverable 3 — rate limits verified on EVERY authentication endpoint (REQ-SEC-03: 10 / minute),
 * with the production limiter (DatabaseRateLimiter, MySQL-backed), plus client-IP resolution behind a proxy.
 */
final class AuthRateLimitTest extends ApiTestCase
{
    use AdminFixtures;

    private const SUITE = 'security-rate-limits';

    public static function tearDownAfterClass(): void
    {
        Phase9Evidence::flush(self::SUITE);
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        parent::setUp();
        self::$pdo->exec('DELETE FROM rate_limit');
        $this->boot(new DatabaseRateLimiter(self::$pdo, $this->clock));
    }

    /** @return array<string,array{0:string,1:string,2:\Closure}> */
    public static function endpoints(): array
    {
        return [
            'member register' => ['POST', '/api/v1/auth/register', fn() => ['FullName' => 'x']],
            'member login' => ['POST', '/api/v1/auth/login', fn() => ['Phone' => self::uniquePhone(), 'Password' => 'wrong-password']],
            'member refresh' => ['POST', '/api/v1/auth/refresh', fn() => ['RefreshToken' => bin2hex(random_bytes(32))]],
            'member forgot password' => ['POST', '/api/v1/auth/password/forgot', fn() => ['Phone' => self::uniquePhone()]],
            'member reset password' => ['POST', '/api/v1/auth/password/reset', fn() => ['Token' => bin2hex(random_bytes(16)), 'Password' => 'NewPass123!', 'PasswordConfirmation' => 'NewPass123!']],
            'staff login' => ['POST', '/api/v1/admin/auth/login', fn() => ['Email' => 'nobody' . random_int(1, 1_000_000) . '@adashe.test', 'Password' => 'wrong-password']],
            'staff refresh' => ['POST', '/api/v1/admin/auth/refresh', fn() => ['RefreshToken' => bin2hex(random_bytes(32))]],
        ];
    }

    /** @dataProvider endpoints */
    public function testTenPerMinutePerIpThen429WithRetryAfterAndReset(string $method, string $path, \Closure $body): void
    {
        $ip = '198.51.100.' . random_int(1, 254);
        $statuses = [];
        for ($i = 1; $i <= 10; $i++) {
            $r = $this->call($method, $path, $body(), [], $ip);
            $this->assertNotSame(429, $r['status'], "attempt $i must be allowed");
            $statuses[] = $r['status'];
        }
        $blocked = $this->call($method, $path, $body(), [], $ip);
        $this->assertSame(429, $blocked['status'], '11th attempt');
        $this->assertSame('RATE_LIMITED', $blocked['json']['error']['code']);
        $retry = (int) $blocked['response']->getHeaderLine('Retry-After');
        $this->assertGreaterThan(0, $retry);
        $this->assertLessThanOrEqual(60, $retry);

        $this->assertNotSame(429, $this->call($method, $path, $body(), [], '192.0.2.' . random_int(1, 254))['status'], 'another IP is unaffected');
        $this->clock->advance('+61 seconds');
        $this->assertNotSame(429, $this->call($method, $path, $body(), [], $ip)['status'], 'window resets');

        Phase9Evidence::record(self::SUITE, "$method $path", [
            'attempts 1–10' => implode(',', array_unique($statuses)), 'attempt 11' => 429, 'Retry-After' => $retry,
            'other IP' => 'allowed', 'after 61 s' => 'allowed']);
    }

    public function testCorrectCredentialsDoNotBypassALockedBucket(): void
    {
        $m = $this->registerMember();
        $admin = $this->createAdmin('TREASURER');
        for ($i = 1; $i <= 10; $i++) {
            $this->call('POST', '/api/v1/auth/login', ['Phone' => $m['input']['Phone'], 'Password' => 'Wrong1!xx'], [], "192.0.2.$i");
            $this->call('POST', '/api/v1/admin/auth/login', ['Email' => $admin['email'], 'Password' => 'wrong-password'], [], "192.0.2.$i");
        }
        $this->assertSame(429, $this->call('POST', '/api/v1/auth/login', ['Phone' => $m['input']['Phone'], 'Password' => 'SecurePass1!'], [], '203.0.113.77')['status'],
            'per-phone bucket across IPs');
        $this->assertSame(429, $this->call('POST', '/api/v1/admin/auth/login', ['Email' => strtoupper($admin['email']), 'Password' => self::$adminPassword], [], '203.0.113.78')['status'],
            'per-email bucket across IPs (case-insensitive)');
        Phase9Evidence::record(self::SUITE, 'Credential-stuffing across IPs', ['member login per phone' => 429, 'staff login per email' => 429]);
    }

    public function testMemberPasswordChangeIsThrottledPerMember(): void
    {
        $m = $this->verifiedMember();
        for ($i = 1; $i <= 10; $i++) {
            $r = $this->call('POST', '/api/v1/me/password', ['CurrentPassword' => 'wrong-one-1', 'Password' => 'NewPass123!', 'PasswordConfirmation' => 'NewPass123!'],
                self::bearer($m['token']), "192.0.2.$i");
            $this->assertSame(422, $r['status']);
        }
        $this->assertSame(429, $this->call('POST', '/api/v1/me/password', ['CurrentPassword' => 'SecurePass1!', 'Password' => 'NewPass123!', 'PasswordConfirmation' => 'NewPass123!'],
            self::bearer($m['token']), '203.0.113.9')['status']);
        Phase9Evidence::record(self::SUITE, 'POST /api/v1/me/password', ['per member across IPs' => '10 then 429']);
    }

    public function testForwardedForIsIgnoredUnlessThePeerIsATrustedProxy(): void
    {
        // default: a client rotating X-Forwarded-For still hits the same REMOTE_ADDR bucket
        for ($i = 1; $i <= 10; $i++) {
            $this->call('POST', '/api/v1/auth/login', ['Phone' => self::uniquePhone(), 'Password' => 'x'], ['X-Forwarded-For' => "100.64.0.$i"], '198.51.100.9');
        }
        $this->assertSame(429, $this->call('POST', '/api/v1/auth/login', ['Phone' => self::uniquePhone(), 'Password' => 'x'],
            ['X-Forwarded-For' => '100.64.9.9'], '198.51.100.9')['status'], 'spoofed XFF ignored without TRUSTED_PROXIES');

        // behind a trusted proxy: each real client gets its own bucket; a spoofed left-most entry does not help
        self::$pdo->exec('DELETE FROM rate_limit');
        $this->boot(new DatabaseRateLimiter(self::$pdo, $this->clock), 'sync', ['TRUSTED_PROXIES' => '10.0.0.0/8, 2001:db8::/32']);
        for ($i = 1; $i <= 10; $i++) {
            $this->call('POST', '/api/v1/auth/login', ['Phone' => self::uniquePhone(), 'Password' => 'x'],
                ['X-Forwarded-For' => "1.2.3.$i, 203.0.113.50"], '10.1.2.3');      // client tried to spoof 1.2.3.x; proxy appended the real one
        }
        $this->assertSame(429, $this->call('POST', '/api/v1/auth/login', ['Phone' => self::uniquePhone(), 'Password' => 'x'],
            ['X-Forwarded-For' => '203.0.113.50'], '10.9.9.9')['status'], 'same real client via another proxy node');
        $this->assertSame(401, $this->call('POST', '/api/v1/auth/login', ['Phone' => self::uniquePhone(), 'Password' => 'x'],
            ['X-Forwarded-For' => '203.0.113.51'], '10.1.2.3')['status'], 'a different real client is not affected by the shared proxy IP');

        // the audit log records the real client address
        $m = $this->registerMember();
        $this->call('POST', '/api/v1/auth/login', ['Phone' => $m['input']['Phone'], 'Password' => 'SecurePass1!'],
            ['X-Forwarded-For' => '203.0.113.200, 10.0.0.7'], '10.1.2.3');
        $this->assertSame('203.0.113.200', $this->scalar("SELECT IpAddress FROM audit_log WHERE Action = 'LOGIN_SUCCEEDED' ORDER BY Id DESC LIMIT 1"));

        Phase9Evidence::record(self::SUITE, 'Client IP behind proxies (TRUSTED_PROXIES)', [
            'default' => 'X-Forwarded-For ignored (REMOTE_ADDR)',
            'trusted proxy' => 'right-most untrusted hop = client; spoofed left-most entries ignored',
            'audit_log.IpAddress' => 'real client']);
    }
}
