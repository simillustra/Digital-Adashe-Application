<?php
declare(strict_types=1);

namespace Adashe\Tests\Integration\Phase9;

use Adashe\Http\Middleware\ClientIpMiddleware;
use Adashe\Http\Middleware\ErrorHandlerMiddleware;
use Adashe\Http\JsonResponder;
use Adashe\Infrastructure\Config\Config;
use Adashe\Infrastructure\Config\ProductionConfigCheck;
use Adashe\Tests\Support\ApiTestCase;
use Adashe\Tests\Support\Phase9Evidence;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Phase 9 deliverable 7 (+ production hygiene): /api/docs is never served in production, production responses
 * carry HSTS, errors never leak internals, unsafe secrets refuse to boot, and bin/check-production-config.php
 * catches a bad production .env.
 */
final class ProductionConfigTest extends ApiTestCase
{
    private const SUITE = 'security-production-config';
    private const DOCS = ['/api/docs', '/api/docs/openapi.yaml', '/api/docs/swagger-init.js'];
    private const PROD = ['APP_ENV' => 'production', 'APP_URL' => 'https://api.digitaladashe.ng',
        'JWT_SECRET' => 'prod-like-secret-0123456789abcdef0123456789abcdef0123'];

    public static function tearDownAfterClass(): void
    {
        Phase9Evidence::flush(self::SUITE);
        parent::tearDownAfterClass();
    }

    public function testDocsAreNeverServedInProductionEvenWhenDocsEnabledIsTrue(): void
    {
        $results = [];
        foreach (['unset' => [], 'DOCS_ENABLED=true' => ['DOCS_ENABLED' => 'true'], 'DOCS_ENABLED=false' => ['DOCS_ENABLED' => 'false']] as $label => $extra) {
            $this->boot(null, 'sync', self::PROD + $extra);
            foreach (self::DOCS as $path) {
                $r = $this->call('GET', $path);
                $this->assertSame(404, $r['status'], "production, $label: $path");
                $this->assertSame('NOT_FOUND', $r['json']['error']['code']);
                $this->assertStringNotContainsString('openapi', strtolower((string) $r['response']->getBody()));
            }
            $results["production, $label"] = '404 on ' . implode(', ', self::DOCS);
        }
        foreach (['staging', 'prod', ''] as $env) {       // anything other than local/testing is production-like
            $this->boot(null, 'sync', ['APP_ENV' => $env, 'DOCS_ENABLED' => 'true'] + self::PROD);
            $this->assertSame(404, $this->call('GET', '/api/docs')['status'], "APP_ENV='$env'");
        }
        $results['APP_ENV=staging / prod / empty'] = '404';
        // still available for local development
        $this->boot(null, 'sync', ['APP_ENV' => 'local']);
        $this->assertSame(200, $this->call('GET', '/api/docs')['status']);
        $this->boot(null, 'sync', ['APP_ENV' => 'local', 'DOCS_ENABLED' => 'false']);
        $this->assertSame(404, $this->call('GET', '/api/docs')['status']);
        $results['local'] = '200 (404 with DOCS_ENABLED=false)';
        Phase9Evidence::record(self::SUITE, '/api/docs in production', $results);
    }

    public function testProductionHeadersIncludeHstsAndNeverTheStack(): void
    {
        $this->boot(null, 'sync', self::PROD);
        $r = $this->call('GET', '/api/v1/health');
        $this->assertSame('max-age=31536000; includeSubDomains', $r['response']->getHeaderLine('Strict-Transport-Security'));
        foreach (['X-Content-Type-Options' => 'nosniff', 'X-Frame-Options' => 'DENY', 'Referrer-Policy' => 'no-referrer', 'Cache-Control' => 'no-store'] as $h => $v) {
            $this->assertSame($v, $r['response']->getHeaderLine($h), $h);
        }
        $this->assertSame("default-src 'none'; frame-ancestors 'none'", $r['response']->getHeaderLine('Content-Security-Policy'));
        $this->assertSame('', $r['response']->getHeaderLine('X-Powered-By'));
        $this->boot(null, 'sync', ['APP_ENV' => 'local']);
        $this->assertSame('', $this->call('GET', '/api/v1/health')['response']->getHeaderLine('Strict-Transport-Security'), 'no HSTS on http dev');

        // an unexpected exception: generic 500 body, details only in the server log
        $logged = [];
        $mw = new ErrorHandlerMiddleware(new JsonResponder(), function (string $l) use (&$logged): void { $logged[] = $l; });
        $res = $mw->process((new Psr17Factory())->createServerRequest('GET', '/x'), new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                throw new \RuntimeException('SQLSTATE[42S02] secret table personal_identity at /srv/app/src/Foo.php');
            }
        });
        $body = (string) $res->getBody();
        $this->assertSame(500, $res->getStatusCode());
        $this->assertStringNotContainsString('SQLSTATE', $body);
        $this->assertStringNotContainsString('/srv/app', $body);
        $this->assertStringContainsString('SQLSTATE', $logged[0]);
        Phase9Evidence::record(self::SUITE, 'Production response hygiene', [
            'HSTS (https APP_URL)' => 'max-age=31536000; includeSubDomains', 'CSP' => "default-src 'none'; frame-ancestors 'none'",
            'X-Powered-By' => 'absent', '500 body' => 'generic INTERNAL_ERROR; details only in server log']);
    }

    public function testUnsafeSecretsRefuseToBoot(): void
    {
        foreach (['short' => 'too-short', 'placeholder' => 'change-me-to-a-long-random-string-0123456789'] as $label => $secret) {
            try {
                Config::fromArray(['APP_ENV' => 'production', 'JWT_SECRET' => $secret]);
                $this->fail("production booted with a $label JWT_SECRET");
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('JWT_SECRET', $e->getMessage());
            }
        }
        $this->expectException(\InvalidArgumentException::class);
        new ClientIpMiddleware('10.0.0.0/8, not-an-ip');
    }

    public function testProductionConfigCheckerFailsAnUnsafeEnvAndPassesAGoodOne(): void
    {
        $good = ['APP_ENV' => 'production', 'APP_DEBUG' => 'false', 'APP_URL' => 'https://api.digitaladashe.ng',
            'JWT_SECRET' => base64_encode(random_bytes(48)), 'JWT_AUDIENCE' => 'digital-adashe-api', 'JWT_ADMIN_AUDIENCE' => 'digital-adashe-admin',
            'DB_USERNAME' => 'adashe_app', 'DB_PASSWORD' => 'x' . bin2hex(random_bytes(8)), 'PASSWORD_RESET_URL' => 'https://app.digitaladashe.ng/reset-password',
            'MAIL_FROM' => 'noreply@digitaladashe.ng', 'QUEUE_DRIVER' => 'deferred', 'RATE_LIMIT_AUTH_PER_MINUTE' => '10',
            'TRUSTED_PROXIES' => '10.0.0.0/8', 'SECURITY_ALERT_EMAILS' => 'security@digitaladashe.ng',
            // Phase 3B: a live pay-in provider, real gate, https return page
            'PAYSTACK_SECRET_KEY' => 'sk_live_' . bin2hex(random_bytes(10)), 'PAYIN_CALLBACK_URL' => 'https://app.digitaladashe.ng/payments/return'];
        $ok = ProductionConfigCheck::run($good);
        $this->assertFalse(ProductionConfigCheck::failed($ok), json_encode(array_filter($ok, fn($f) => $f['level'] !== 'PASS')));
        $this->assertSame([], array_values(array_filter($ok, fn($f) => $f['level'] === 'WARN')), 'a complete production env has no warnings');

        $bad = ['APP_ENV' => 'local', 'APP_DEBUG' => 'true', 'APP_URL' => 'http://localhost:8080', 'JWT_SECRET' => 'change-me-to-a-long-random-string',
            'DB_USERNAME' => 'root', 'DB_PASSWORD' => '', 'PASSWORD_RESET_URL' => 'http://localhost:4300/reset-password', 'MAIL_FROM' => 'noreply@digitaladashe.local',
            'RATE_LIMIT_AUTH_PER_MINUTE' => '200', 'ARGON2_MEMORY_COST' => '8192', 'TRUSTED_PROXIES' => '0.0.0.0/0', 'DOCS_ENABLED' => 'true',
            'PAYMENT_GATE' => 'DECLARED', 'PAYIN_HTTP_SIMULATOR' => '1', 'PAYIN_CALLBACK_URL' => 'http://localhost:4300/payments/return'];
        $failed = array_column(array_filter(ProductionConfigCheck::run($bad), fn($f) => $f['level'] === 'FAIL'), 'key');
        foreach (['APP_ENV', 'APP_DEBUG', 'APP_URL', 'JWT_SECRET', 'DB_USERNAME', 'DB_PASSWORD', 'PASSWORD_RESET_URL', 'MAIL_FROM',
                  'RATE_LIMIT_AUTH_PER_MINUTE', 'ARGON2_*', 'TRUSTED_PROXIES', 'JWT_AUDIENCE / JWT_ADMIN_AUDIENCE',
                  'PAYMENT_GATE', 'PAYIN_HTTP_SIMULATOR', 'PAYIN_CALLBACK_URL'] as $key) {
            $this->assertContains($key, $failed, "$key must FAIL");
        }
        // the development .env.example must never pass as production
        $example = [];
        foreach (file(dirname(__DIR__, 3) . '/.env.example', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            if ($line[0] !== '#' && str_contains($line, '=')) {
                [$k, $v] = explode('=', $line, 2);
                $example[$k] = trim($v, '"');
            }
        }
        $this->assertTrue(ProductionConfigCheck::failed(ProductionConfigCheck::run($example)));
        Phase9Evidence::record(self::SUITE, 'bin/check-production-config.php', ['good production env' => '0 FAIL, 0 WARN',
            'unsafe env' => count($failed) . ' FAIL: ' . implode(', ', $failed), '.env.example as production' => 'FAIL (as intended)']);
    }

    /** RUNBOOK.md → Rotate JWT secret: after a suspected leak, every session is revoked (bin/revoke-sessions.php). */
    public function testRevokeAllSessionsSignsEveryoneOutAndIsAudited(): void
    {
        $m = $this->verifiedMember();
        $login = $this->call('POST', '/api/v1/auth/login', ['Phone' => $m['input']['Phone'], 'Password' => 'SecurePass1!'])['json']['data'];
        $staffEmail = 'ops.' . bin2hex(random_bytes(4)) . '@adashe.test';
        self::$pdo->prepare("INSERT INTO admin_user (Uuid, FullName, Email, PasswordHash, Role, IsActive, MustChangePassword) VALUES (UUID(), 'Ops', ?, ?, 'CEO', 1, 0)")
            ->execute([$staffEmail, (new \Adashe\Infrastructure\Security\PasswordHasher(8192, 1, 1))->hash('Ops-Password-123')]);
        $staff = $this->call('POST', '/api/v1/admin/auth/login', ['Email' => $staffEmail, 'Password' => 'Ops-Password-123'])['json']['data'];
        $this->assertSame(200, $this->call('GET', '/api/v1/me/wallet', null, self::bearer($m['token']))['status']);

        $n = (new \Adashe\Infrastructure\Persistence\SessionRevoker(self::$pdo, new \Adashe\Infrastructure\Persistence\AuditLogger(self::$pdo)))
            ->revokeAll('all', 'Phase 9 test: JWT secret rotated', \Adashe\Infrastructure\Clock\DbTime::format($this->clock->now()));
        $this->assertGreaterThanOrEqual(2, $n['members']);
        $this->assertGreaterThanOrEqual(1, $n['staff']);
        $this->assertSame(401, $this->call('GET', '/api/v1/me/wallet', null, self::bearer($m['token']))['status'], 'member access token refused');
        $this->assertSame(401, $this->call('POST', '/api/v1/auth/refresh', ['RefreshToken' => $login['RefreshToken']])['status'], 'member refresh refused');
        $this->assertSame(401, $this->call('GET', '/api/v1/admin/auth/me', null, self::bearer($staff['AccessToken']))['status'], 'staff access refused');
        $this->assertSame(401, $this->call('POST', '/api/v1/admin/auth/refresh', ['RefreshToken' => $staff['RefreshToken']])['status'], 'staff refresh refused');
        $this->assertSame(200, $this->call('POST', '/api/v1/auth/login', ['Phone' => $m['input']['Phone'], 'Password' => 'SecurePass1!'])['status'], 'signing in again works');
        $a = $this->row("SELECT ActorType, NewValues FROM audit_log WHERE Action = 'ALL_SESSIONS_REVOKED' ORDER BY Id DESC LIMIT 1");
        $this->assertSame('SYSTEM', $a['ActorType']);
        $this->assertStringContainsString('JWT secret rotated', $a['NewValues']);
        Phase9Evidence::record(self::SUITE, 'bin/revoke-sessions.php (JWT rotation / incident)', ['member access + refresh' => '401', 'staff access + refresh' => '401',
            'new sign-in' => '200', 'audit' => 'ALL_SESSIONS_REVOKED (SYSTEM, with reason and counts)']);
    }

    /** RUNBOOK.md → Rotate JWT secret (routine): old access tokens die at once; members stay signed in through refresh. */
    public function testRotatingTheJwtSecretInvalidatesAccessTokensButNotRefreshTokens(): void
    {
        $this->boot(null, 'sync', ['JWT_SECRET' => 'old-secret-0123456789abcdef0123456789abcdef-old']);
        $m = $this->registerMember();
        $old = $m['data'];
        $this->assertSame(200, $this->call('GET', '/api/v1/me/wallet', null, self::bearer($old['AccessToken']))['status']);
        $this->boot(null, 'sync', ['JWT_SECRET' => 'new-secret-0123456789abcdef0123456789abcdef-new']);
        $this->assertSame(401, $this->call('GET', '/api/v1/me/wallet', null, self::bearer($old['AccessToken']))['status'], 'old access token refused');
        $r = $this->call('POST', '/api/v1/auth/refresh', ['RefreshToken' => $old['RefreshToken']]);
        $this->assertSame(200, $r['status'], 'opaque refresh token still valid (stored hashed, not signed with the JWT secret)');
        $this->assertSame(200, $this->call('GET', '/api/v1/me/wallet', null, self::bearer($r['json']['data']['AccessToken']))['status']);
        Phase9Evidence::record(self::SUITE, 'JWT_SECRET rotation', ['old access token' => '401', 'refresh token' => '200 → new access token works',
            'after a leak' => 'also run bin/revoke-sessions.php --scope=all']);
    }
}
