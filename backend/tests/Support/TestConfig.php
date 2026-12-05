<?php
declare(strict_types=1);

namespace Adashe\Tests\Support;

use Adashe\Infrastructure\Config\Config;

/**
 * The configuration every test boots the API with — shared by ApiTestCase and by the separate worker processes of
 * the concurrency tests (tests/Support/concurrent-request.php), so both sign and verify the same tokens.
 */
final class TestConfig
{
    /** @param array<string,string> $overrides */
    public static function make(array $overrides = []): Config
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
}
