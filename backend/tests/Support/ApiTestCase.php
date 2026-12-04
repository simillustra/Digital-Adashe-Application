<?php
declare(strict_types=1);

namespace Adashe\Tests\Support;

use Adashe\Http\Application;
use Adashe\Infrastructure\Clock\FrozenClock;
use Adashe\Infrastructure\Config\Config;
use Adashe\Infrastructure\Database\ConnectionFactory;
use Adashe\Infrastructure\RateLimit\InMemoryRateLimiter;
use Adashe\Infrastructure\RateLimit\RateLimiterInterface;
use Nyholm\Psr7\Factory\Psr17Factory;
use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

/**
 * Runs the real Application (router, middleware, services, MySQL) in-process
 * against the *_test database, with:
 *   - a FrozenClock (time travel for expiry tests)
 *   - a capturing mail transport instead of mail()   (API-First PRD §7)
 *   - the sync queue, so notification rows are final when the request returns
 *   - an in-memory rate limiter (each test starts fresh) unless a test swaps it
 *
 * Requires DB_TEST_* in backend/.env. The *_test DB is provisioned automatically
 * (TestDatabase). Fails — never skips — if MySQL is unreachable.
 */
abstract class ApiTestCase extends TestCase
{
    protected static ?PDO $pdo = null;
    protected FrozenClock $clock;
    protected Application $app;
    /** @var list<array{to:string,subject:string,html:string,headers:string}> */
    protected array $mails = [];
    protected bool $mailSucceeds = true;
    /** @var list<string> */
    protected array $errorLog = [];

    public static function setUpBeforeClass(): void
    {
        try {
            TestDatabase::ensureProvisioned();   // creates + migrates + seeds the *_test DB once per run
        } catch (\Throwable $e) {
            self::fail($e->getMessage());
        }
        self::$pdo ??= ConnectionFactory::create(self::config(), 'DB_TEST_');
    }

    protected function setUp(): void
    {
        $this->clock = new FrozenClock();
        $this->mails = [];
        $this->errorLog = [];
        $this->mailSucceeds = true;
        $this->boot();
    }

    /** @param array<string,string> $configOverrides */
    protected function boot(?RateLimiterInterface $limiter = null, string $queue = 'sync', array $configOverrides = [],
                            ?\Adashe\Application\Board\ContributionGate $contributionGate = null,
                            ?\Adashe\Infrastructure\Payment\HttpTransport $payinHttp = null): void
    {
        $this->app = new Application(self::config($configOverrides), array_filter([
            'contribution_gate' => $contributionGate,
            'payin_http' => $payinHttp,
        ]) + [
            'pdo' => self::$pdo,
            'clock' => $this->clock,
            'queue' => $queue,
            'rate_limiter' => $limiter ?? new InMemoryRateLimiter($this->clock),
            'error_logger' => function (string $line): void { $this->errorLog[] = $line; },
            'mail_transport' => function (string $to, string $subject, string $html, string $headers): bool {
                $this->mails[] = compact('to', 'subject', 'html', 'headers');
                return $this->mailSucceeds;
            },
        ]);
    }

    /** @param array<string,string> $overrides */
    protected static function config(array $overrides = []): Config
    {
        // A test that boots as production gets the production gate (DECLARED is refused outside local/testing).
        $env = $overrides['APP_ENV'] ?? 'testing';
        return Config::fromArray($overrides + [
            'APP_ENV' => 'testing',
            'APP_URL' => 'http://localhost:8080',
            'JWT_SECRET' => 'test-only-secret-0123456789abcdef0123456789abcdef',
            'JWT_ACCESS_TTL' => '900',
            'JWT_REFRESH_TTL' => '2592000',
            'PASSWORD_RESET_TTL_MINUTES' => '60',
            'PASSWORD_RESET_URL' => 'http://localhost:4200/reset-password',
            'MAIL_FROM' => 'noreply@digitaladashe.local',
            // Phase 3B: the production gate is PAYMENT_INTENT (a provider-confirmed pay-in). Tests whose subject is
            // not payment (Phases 3–9) keep the self-declared CASH path; PayInApiTest boots with PAYMENT_INTENT.
            'PAYMENT_GATE' => in_array($env, ['local', 'testing'], true) ? 'DECLARED' : 'PAYMENT_INTENT',
            // Cheaper Argon2id for test speed; algorithm is still Argon2id.
            'ARGON2_MEMORY_COST' => '8192',
            'ARGON2_TIME_COST' => '1',
            'DB_TEST_HOST' => getenv('DB_TEST_HOST') ?: '127.0.0.1',
            'DB_TEST_PORT' => getenv('DB_TEST_PORT') ?: '3306',
            'DB_TEST_DATABASE' => getenv('DB_TEST_DATABASE') ?: '',
            'DB_TEST_USERNAME' => getenv('DB_TEST_USERNAME') ?: 'root',
            'DB_TEST_PASSWORD' => getenv('DB_TEST_PASSWORD') ?: '',
        ]);
    }

    // ---------------------------------------------------------------- HTTP

    /**
     * @param array<string,mixed>|string|null $body array -> JSON; string -> raw
     * @param array<string,string> $headers
     * @return array{status:int,json:array<string,mixed>|null,response:ResponseInterface}
     */
    protected function call(string $method, string $path, array|string|null $body = null, array $headers = [], string $ip = '203.0.113.10'): array
    {
        $f = new Psr17Factory();
        $request = $f->createServerRequest($method, 'http://localhost' . $path, ['REMOTE_ADDR' => $ip])
            ->withHeader('Accept', 'application/json')
            ->withHeader('User-Agent', 'PHPUnit');
        if ($body !== null) {
            $request = $request->withHeader('Content-Type', 'application/json')
                ->withBody($f->createStream(is_string($body) ? $body : json_encode($body, JSON_THROW_ON_ERROR)));
        }
        foreach ($headers as $k => $v) {
            $request = $request->withHeader($k, $v);
        }
        $response = $this->app->handle($request);
        $raw = (string) $response->getBody();
        return [
            'status' => $response->getStatusCode(),
            'json' => $raw === '' || !str_contains($response->getHeaderLine('Content-Type'), 'json') ? null
                : json_decode($raw, true, 512, JSON_THROW_ON_ERROR),
            'response' => $response,
        ];
    }

    /** The server-side exceptions captured during this test (what a 500 hides), for assertion messages. */
    protected function serverLog(): string
    {
        return $this->errorLog === [] ? '' : "\nServer log (last 5):\n" . implode("\n", array_slice($this->errorLog, -5));
    }

    protected static function bearer(string $token): array
    {
        return ['Authorization' => 'Bearer ' . $token];
    }

    // ------------------------------------------------------------ fixtures

    protected static function uniquePhone(): string
    {
        return '+234' . random_int(7000000000, 9099999999);
    }

    /** @return array<string,string> */
    protected static function registration(array $overrides = []): array
    {
        return array_merge([
            'FullName' => 'Adaobi Okonkwo',
            'Phone' => self::uniquePhone(),
            'Email' => 'member' . bin2hex(random_bytes(5)) . '@example.com',
            'GovIdType' => 'NIN',
            'GovIdNumber' => (string) random_int(10000000000, 99999999999),
            'Password' => 'SecurePass1!',
            'PasswordConfirmation' => 'SecurePass1!',
        ], $overrides);
    }

    /** @return array{input:array<string,string>,data:array<string,mixed>} */
    protected function registerMember(array $overrides = []): array
    {
        $input = self::registration($overrides);
        $r = $this->call('POST', '/api/v1/auth/register', $input);
        $this->assertSame(201, $r['status'], json_encode($r['json']) . $this->serverLog());
        return ['input' => $input, 'data' => $r['json']['data']];
    }

    /**
     * A registered member; KYC set to VERIFIED directly in the DB (the admin KYC endpoint is Phase 5).
     * @return array{token:string,uuid:string,id:int,input:array<string,string>}
     */
    protected function verifiedMember(array $overrides = [], string $kyc = 'VERIFIED'): array
    {
        $m = $this->registerMember($overrides);
        $uuid = $m['data']['PersonalIdentity']['Uuid'];
        self::$pdo->prepare('UPDATE personal_identity SET KycStatus = ? WHERE Uuid = ?')->execute([$kyc, $uuid]);
        return ['token' => $m['data']['AccessToken'], 'uuid' => $uuid, 'id' => $this->identityId($uuid), 'input' => $m['input']];
    }

    protected static function newKey(): string
    {
        return \Adashe\Infrastructure\Security\Random::uuid();
    }

    /** @return array{status:int,json:array<string,mixed>|null,response:\Psr\Http\Message\ResponseInterface} */
    protected function createBc(string $token, array $body = ['PaymentMethod' => 'CASH'], ?string $key = null): array
    {
        return $this->call('POST', '/api/v1/board-contributions', $body,
            self::bearer($token) + ['Idempotency-Key' => $key ?? self::newKey()]);
    }

    protected function scalar(string $sql, array $params = []): mixed
    {
        $st = self::$pdo->prepare($sql);
        $st->execute($params);
        return $st->fetchColumn();
    }

    /** @return array<string,mixed> */
    protected function row(string $sql, array $params = []): array
    {
        $st = self::$pdo->prepare($sql);
        $st->execute($params);
        return $st->fetch() ?: [];
    }

    protected function identityId(string $uuid): int
    {
        return (int) $this->scalar('SELECT Id FROM personal_identity WHERE Uuid = ?', [$uuid]);
    }

    /** Pull the reset token out of the captured auth.password_reset email. */
    protected function tokenFromLastMail(): string
    {
        $mail = end($this->mails);
        $this->assertNotFalse($mail, 'No email was captured.');
        $this->assertMatchesRegularExpression('/#token=([A-Za-z0-9_-]{43})/', $mail['html']);
        preg_match('/#token=([A-Za-z0-9_-]{43})/', $mail['html'], $m);
        return $m[1];
    }
}
