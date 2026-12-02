<?php
declare(strict_types=1);

/**
 * Phase 2 — Evidence Gate: exercises the auth API over real HTTP and records a
 * redacted transcript plus the resulting notification / audit rows.
 *
 * 1. Start the API in another terminal:   composer serve
 * 2. Run:                                  php bin/phase2-evidence.php [http://localhost:8080]
 *
 * Writes ../evidence/phase2/http_transcript.txt and db_rows.txt.
 * Tokens are redacted (first 12 chars + length). Uses a fresh random phone each
 * run; the member it creates stays in the database (use a dev database).
 * Exit 0 only if every step returned the expected status.
 */

use Adashe\Infrastructure\Config\Config;
use Adashe\Infrastructure\Database\ConnectionFactory;

require dirname(__DIR__) . '/vendor/autoload.php';

$base = rtrim($argv[1] ?? 'http://localhost:8080', '/');
$out = dirname(__DIR__, 2) . '/evidence/phase2';
@mkdir($out, 0775, true);

$log = '# Phase 2 HTTP evidence — ' . gmdate('Y-m-d\TH:i\Z') . " — $base\n\n";
$fail = 0;

/** @return array{int,array<string,string>,mixed} */
$call = function (string $method, string $path, ?array $body = null, ?string $bearer = null) use ($base): array {
    $headers = ['Accept: application/json', 'Content-Type: application/json', 'X-Request-Id: ' . sprintf('%08x-0000-4000-8000-%012x', time(), random_int(0, 0xffffffffffff))];
    if ($bearer !== null) {
        $headers[] = 'Authorization: Bearer ' . $bearer;
    }
    $ctx = stream_context_create(['http' => [
        'method' => $method, 'header' => implode("\r\n", $headers), 'ignore_errors' => true, 'timeout' => 15,
        'content' => $body === null ? '' : json_encode($body),
    ]]);
    $raw = @file_get_contents($base . $path, false, $ctx);
    if ($raw === false) {
        fwrite(STDERR, "Cannot reach $base — is `composer serve` running?\n");
        exit(2);
    }
    $respHeaders = [];
    $status = 0;
    foreach ($http_response_header ?? [] as $h) {
        if (preg_match('#^HTTP/\S+ (\d{3})#', $h, $m)) {
            $status = (int) $m[1];
        } elseif (str_contains($h, ':')) {
            [$k, $v] = explode(':', $h, 2);
            $respHeaders[trim($k)] = trim($v);
        }
    }
    return [$status, $respHeaders, $raw === '' ? null : json_decode($raw, true)];
};

$redact = function (mixed $v) use (&$redact): mixed {
    if (is_array($v)) {
        foreach ($v as $k => $x) {
            $v[$k] = in_array($k, ['AccessToken', 'RefreshToken', 'Password', 'PasswordConfirmation', 'Token'], true) && is_string($x)
                ? substr($x, 0, 12) . '…[redacted, ' . strlen($x) . ' chars]'
                : $redact($x);
        }
    }
    return $v;
};

$step = function (string $title, int $expected, string $method, string $path, ?array $body = null, ?string $bearer = null)
    use ($call, $redact, &$log, &$fail): array {
    [$status, $headers, $json] = $call($method, $path, $body, $bearer);
    $ok = $status === $expected;
    $fail += $ok ? 0 : 1;
    $log .= sprintf("## %s — expect %d, got %d  [%s]\n", $title, $expected, $status, $ok ? 'PASS' : 'FAIL');
    $log .= "$method $path" . ($bearer ? '  (Authorization: Bearer …)' : '') . "\n";
    if ($body !== null) {
        $log .= 'Request:  ' . json_encode($redact($body), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    }
    foreach (['X-Request-Id', 'Retry-After', 'Cache-Control', 'WWW-Authenticate'] as $h) {
        if (isset($headers[$h])) {
            $log .= "$h: {$headers[$h]}\n";
        }
    }
    $log .= 'Response: ' . ($json === null ? '(empty body)' : json_encode($redact($json), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)) . "\n\n";
    return is_array($json) ? $json : [];
};

$phone = '+23480' . random_int(10000000, 99999999);
$email = 'evidence+' . bin2hex(random_bytes(3)) . '@example.com';
$reg = [
    'FullName' => 'Evidence Member', 'Phone' => $phone, 'Email' => $email, 'GovIdType' => 'NIN',
    'GovIdNumber' => (string) random_int(10000000000, 99999999999), 'Password' => 'SecurePass1!',
    'PasswordConfirmation' => 'SecurePass1!', 'KycStatus' => 'VERIFIED',
];

$r = $step('1. Register (KycStatus in body must be ignored)', 201, 'POST', '/api/v1/auth/register', $reg);
$access = $r['data']['AccessToken'] ?? '';
$refresh = $r['data']['RefreshToken'] ?? '';
$step('2. Duplicate phone', 409, 'POST', '/api/v1/auth/register', ['GovIdNumber' => (string) random_int(10000000000, 99999999999)] + $reg);
$step('3. Validation error', 422, 'POST', '/api/v1/auth/register', ['FullName' => 'A', 'Phone' => '0801']);
$step('4. Me', 200, 'GET', '/api/v1/auth/me', null, $access);
$step('5. Login — wrong password', 401, 'POST', '/api/v1/auth/login', ['Phone' => $phone, 'Password' => 'WrongPass1!']);
$step('6. Login — OK', 200, 'POST', '/api/v1/auth/login', ['Phone' => $phone, 'Password' => 'SecurePass1!']);
$r = $step('7. Refresh — rotation', 200, 'POST', '/api/v1/auth/refresh', ['RefreshToken' => $refresh]);
$newAccess = $r['data']['AccessToken'] ?? '';
$step('8. Refresh — replay of the spent token (session revoked)', 401, 'POST', '/api/v1/auth/refresh', ['RefreshToken' => $refresh]);
$step('9. Me with the rotated access token after reuse detection', 401, 'GET', '/api/v1/auth/me', null, $newAccess);
$r = $step('10. Login again', 200, 'POST', '/api/v1/auth/login', ['Phone' => $phone, 'Password' => 'SecurePass1!']);
$step('11. Logout', 204, 'POST', '/api/v1/auth/logout', null, $r['data']['AccessToken'] ?? '');
$step('12. Me after logout', 401, 'GET', '/api/v1/auth/me', null, $r['data']['AccessToken'] ?? '');
$step('13. Forgot password — existing account', 200, 'POST', '/api/v1/auth/password/forgot', ['Phone' => $phone]);
$step('14. Forgot password — unknown account (identical body)', 200, 'POST', '/api/v1/auth/password/forgot', ['Phone' => '+23480' . random_int(10000000, 99999999)]);
$step('15. Reset with an invalid token', 422, 'POST', '/api/v1/auth/password/reset', ['Token' => str_repeat('x', 43), 'Password' => 'NewSecurePass1!', 'PasswordConfirmation' => 'NewSecurePass1!']);
$step('16. Login with empty body', 422, 'POST', '/api/v1/auth/login', null);

// Rate limit: hammer login from this IP
$codes = [];
for ($i = 0; $i < 12; $i++) {
    [$s] = $call('POST', '/api/v1/auth/login', ['Phone' => '+23480' . random_int(10000000, 99999999), 'Password' => 'x']);
    $codes[] = $s;
}
$limited = in_array(429, $codes, true);
$fail += $limited ? 0 : 1;
$log .= '## 17. Rate limit — 12 rapid logins from one IP: ' . implode(',', $codes) . '  [' . ($limited ? 'PASS' : 'FAIL') . "]\n\n";

$log .= ($fail === 0 ? 'ALL STEPS PASS' : "$fail STEP(S) FAILED") . "\n";
file_put_contents("$out/http_transcript.txt", $log);

// DB rows produced by this run (notification + audit), no secrets
$db = '';
try {
    $pdo = ConnectionFactory::create(Config::fromEnvironment(dirname(__DIR__) . '/.env'));
    $q = $pdo->prepare('SELECT Id, Uuid, KycStatus, AccountStatus, LEFT(PasswordHash, 31) AS PasswordHashPrefix FROM personal_identity WHERE Phone = ?');
    $q->execute([$phone]);
    $pi = $q->fetch();
    $db .= "personal_identity:\n" . json_encode($pi, JSON_PRETTY_PRINT) . "\n\n";
    foreach ([
        'notification' => 'SELECT Id, Channel, TemplateKey, Recipient, Title, Body, Status, Attempts, ProviderMessageId, ErrorMessage, SentAt FROM notification WHERE PersonalIdentityId = ? ORDER BY Id',
        'audit_log' => 'SELECT Id, ActorType, Action, EntityType, EntityId, NewValues, CreatedAt FROM audit_log WHERE (EntityType = \'personal_identity\' AND EntityId = ?) OR (ActorId = ? AND ActorType = \'MEMBER\') ORDER BY Id',
        'auth_session' => 'SELECT Id, RevokedReason, RevokedAt IS NOT NULL AS Revoked FROM auth_session WHERE PersonalIdentityId = ? ORDER BY Id',
    ] as $table => $sql) {
        $q = $pdo->prepare($sql);
        $q->execute(str_contains($sql, 'ActorId = ?') ? [$pi['Id'], $pi['Id']] : [$pi['Id']]);
        $db .= "$table:\n" . json_encode($q->fetchAll(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n\n";
    }
} catch (Throwable $e) {
    $db .= 'Could not read DB rows: ' . $e->getMessage() . "\n";
}
file_put_contents("$out/db_rows.txt", $db);

fwrite(STDOUT, ($fail === 0 ? 'PHASE 2 HTTP EVIDENCE: PASS' : "PHASE 2 HTTP EVIDENCE: FAIL ($fail)") . "\nWritten to evidence/phase2/\n");
exit($fail === 0 ? 0 : 1);
