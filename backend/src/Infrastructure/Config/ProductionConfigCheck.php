<?php
declare(strict_types=1);

namespace Adashe\Infrastructure\Config;

/**
 * Production configuration hygiene (Phase 9 deliverable 7 + runbooks). Pure: reads a key → value map, returns findings.
 * Used by `php bin/check-production-config.php` before every deploy; FAIL blocks the release, WARN needs a decision.
 */
final class ProductionConfigCheck
{
    public const FAIL = 'FAIL';
    public const WARN = 'WARN';
    public const PASS = 'PASS';

    /**
     * @param array<string,string> $env
     * @return list<array{level:string,key:string,message:string}>
     */
    public static function run(array $env): array
    {
        $out = [];
        $get = fn(string $k): string => trim((string) ($env[$k] ?? ''));
        $bool = fn(string $k, bool $d): bool => $get($k) === '' ? $d : in_array(strtolower($get($k)), ['1', 'true', 'yes', 'on'], true);
        $add = function (bool $ok, string $level, string $key, string $message) use (&$out): void {
            $out[] = ['level' => $ok ? self::PASS : $level, 'key' => $key, 'message' => $message];
        };

        $add($get('APP_ENV') === 'production', self::FAIL, 'APP_ENV', 'must be "production" (anything else enables dev behaviour such as Swagger UI)');
        $add(!$bool('APP_DEBUG', false), self::FAIL, 'APP_DEBUG', 'must be false');
        $add(str_starts_with($get('APP_URL'), 'https://'), self::FAIL, 'APP_URL', 'must be the public https:// origin of the API (also enables HSTS)');

        $secret = $get('JWT_SECRET');
        $add(strlen($secret) >= 32 && !str_starts_with($secret, 'change-me') && !str_contains(strtolower($secret), 'dev-only')
            && !str_contains(strtolower($secret), 'test-only'), self::FAIL, 'JWT_SECRET', '≥ 32 random bytes, not a placeholder / dev / test value');
        $add(($get('JWT_ACCESS_TTL') ?: '900') === '900', self::WARN, 'JWT_ACCESS_TTL', 'PRD: 15 minutes (900)');
        $add(($get('JWT_REFRESH_TTL') ?: '2592000') === '2592000', self::WARN, 'JWT_REFRESH_TTL', 'PRD: 30 days (2592000)');
        $add($get('JWT_AUDIENCE') !== '' && $get('JWT_ADMIN_AUDIENCE') !== '' && $get('JWT_AUDIENCE') !== $get('JWT_ADMIN_AUDIENCE'),
            self::FAIL, 'JWT_AUDIENCE / JWT_ADMIN_AUDIENCE', 'both set and different (member tokens must never work on admin routes)');

        $add(!$bool('DOCS_ENABLED', false), self::WARN, 'DOCS_ENABLED', 'ignored in production (docs are never served) — remove it to avoid confusion');
        $add(strtolower($get('DB_USERNAME')) !== 'root' && $get('DB_USERNAME') !== '', self::FAIL, 'DB_USERNAME',
            'a restricted runtime account (SELECT/INSERT/UPDATE/DELETE/EXECUTE), never root — migrations use a separate owner account');
        $add($get('DB_PASSWORD') !== '', self::FAIL, 'DB_PASSWORD', 'must be set');
        $add($get('DB_TEST_DATABASE') === '', self::WARN, 'DB_TEST_*', 'test database settings do not belong on a production server');

        $add(str_starts_with($get('PASSWORD_RESET_URL'), 'https://'), self::FAIL, 'PASSWORD_RESET_URL', 'https:// member web reset page (the token travels in the link)');
        $add((int) ($get('PASSWORD_RESET_TTL_MINUTES') ?: '60') <= 60, self::WARN, 'PASSWORD_RESET_TTL_MINUTES', '≤ 60 minutes');
        $add(filter_var($get('MAIL_FROM'), FILTER_VALIDATE_EMAIL) !== false && !str_ends_with($get('MAIL_FROM'), '.local'), self::FAIL, 'MAIL_FROM',
            'a real sender address on the cooperative\'s domain (SPF/DKIM aligned)');
        $add($bool('NOTIFY_EMAIL_ENABLED', true), self::WARN, 'NOTIFY_EMAIL_ENABLED', 'members get no emails while false');
        $add(($get('QUEUE_DRIVER') ?: 'deferred') === 'deferred', self::WARN, 'QUEUE_DRIVER', 'deferred: emails and progression run after the response');

        // Phase 3B pay-in: real payments only, real keys, no simulator.
        $add(in_array(strtoupper($get('PAYMENT_GATE') ?: 'PAYMENT_INTENT'), ['PAYMENT_INTENT'], true), self::FAIL, 'PAYMENT_GATE',
            'PAYMENT_INTENT (or unset): a Board Contribution needs a provider-confirmed payment; DECLARED is a local/test stub');
        $add(!$bool('PAYIN_HTTP_SIMULATOR', false), self::FAIL, 'PAYIN_HTTP_SIMULATOR', 'the pay-in simulator must never run in production');
        $add($get('PAYSTACK_SECRET_KEY') !== '' || ($get('FLUTTERWAVE_SECRET_KEY') !== '' && $get('FLUTTERWAVE_SECRET_HASH') !== ''), self::WARN,
            'PAYSTACK_* / FLUTTERWAVE_*', 'no pay-in provider configured: members cannot pay contributions');
        $add(!str_starts_with($get('PAYSTACK_SECRET_KEY'), 'sk_test_') && !str_contains($get('FLUTTERWAVE_SECRET_KEY'), '_TEST'), self::WARN,
            'PAYSTACK_SECRET_KEY / FLUTTERWAVE_SECRET_KEY', 'sandbox (test) keys in production: payments will not be real');
        $add($get('PAYIN_CALLBACK_URL') === '' || str_starts_with($get('PAYIN_CALLBACK_URL'), 'https://'), self::FAIL, 'PAYIN_CALLBACK_URL',
            'https:// member web page the provider returns to after checkout');

        $auth = (int) ($get('RATE_LIMIT_AUTH_PER_MINUTE') ?: '10');
        $api = (int) ($get('RATE_LIMIT_API_PER_MINUTE') ?: '120');
        $add($auth >= 1 && $auth <= 10, self::FAIL, 'RATE_LIMIT_AUTH_PER_MINUTE', 'REQ-SEC-03: at most 10 per minute');
        $add($api >= 1 && $api <= 120, self::WARN, 'RATE_LIMIT_API_PER_MINUTE', 'REQ-SEC-03: 120 per minute');
        $add((int) ($get('ARGON2_MEMORY_COST') ?: '65536') >= 65536 && (int) ($get('ARGON2_TIME_COST') ?: '4') >= 4, self::FAIL,
            'ARGON2_*', 'Argon2id at least 64 MiB / 4 iterations (lower values are for tests only)');

        $proxies = $get('TRUSTED_PROXIES');
        $validProxies = true;
        foreach (array_filter(array_map('trim', explode(',', $proxies))) as $p) {
            [$ip, $bits] = str_contains($p, '/') ? explode('/', $p, 2) : [$p, null];
            $validProxies = $validProxies && filter_var($ip, FILTER_VALIDATE_IP) !== false && ($bits === null || ctype_digit($bits));
            if (in_array($p, ['0.0.0.0/0', '::/0'], true)) {
                $validProxies = false;
            }
        }
        $add($validProxies, self::FAIL, 'TRUSTED_PROXIES', 'only your proxy / load balancer addresses (never 0.0.0.0/0)');
        $add($proxies !== '', self::WARN, 'TRUSTED_PROXIES', 'empty: correct only if PHP receives client connections directly; behind a proxy all clients would share one rate-limit bucket');
        $add($get('SECURITY_ALERT_EMAILS') !== '', self::WARN, 'SECURITY_ALERT_EMAILS', 'no one is emailed about CRITICAL security incidents');
        return $out;
    }

    /** @param list<array{level:string}> $findings */
    public static function failed(array $findings): bool
    {
        return in_array(self::FAIL, array_column($findings, 'level'), true);
    }
}
