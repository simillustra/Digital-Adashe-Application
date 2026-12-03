<?php
declare(strict_types=1);

/**
 * Phase 3 — Evidence Gate: Board Contributions over real HTTP.
 *
 * 1. composer serve            (another terminal)
 * 2. php bin/phase3-evidence.php [http://localhost:8080]
 *
 * Writes ../evidence/phase3/http_transcript.txt and placement_tree.txt.
 * Creates throw-away members in the database from backend/.env (use a DEV database).
 * KYC is set to VERIFIED directly in the DB because the admin KYC endpoint is Phase 5;
 * the transcript says so. Tokens are redacted. Exit 0 only if every step passes.
 */

use Adashe\Infrastructure\Config\Config;
use Adashe\Infrastructure\Database\ConnectionFactory;
use Adashe\Infrastructure\Security\Random;

require dirname(__DIR__) . '/vendor/autoload.php';

$base = rtrim($argv[1] ?? 'http://localhost:8080', '/');
$out = dirname(__DIR__, 2) . '/evidence/phase3';
@mkdir($out, 0775, true);
$pdo = ConnectionFactory::create(Config::fromEnvironment(dirname(__DIR__) . '/.env'));

$log = '# Phase 3 HTTP evidence — ' . gmdate('Y-m-d\TH:i\Z') . " — $base\n\n";
$fail = 0;

/** @return array{int,array<string,string>,mixed,string} */
$call = function (string $method, string $path, ?array $body = null, ?string $bearer = null, array $extra = []) use ($base): array {
    $headers = ['Accept: application/json', 'Content-Type: application/json'];
    if ($bearer !== null) {
        $headers[] = 'Authorization: Bearer ' . $bearer;
    }
    foreach ($extra as $k => $v) {
        $headers[] = "$k: $v";
    }
    $ctx = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $headers),
        'ignore_errors' => true, 'timeout' => 15, 'content' => $body === null ? '' : json_encode($body)]]);
    $raw = @file_get_contents($base . $path, false, $ctx);
    if ($raw === false) {
        fwrite(STDERR, "Cannot reach $base — is `composer serve` running?\n");
        exit(2);
    }
    $status = 0;
    $h = [];
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#^HTTP/\S+ (\d{3})#', $line, $m)) {
            $status = (int) $m[1];
        } elseif (str_contains($line, ':')) {
            [$k, $v] = explode(':', $line, 2);
            $h[trim($k)] = trim($v);
        }
    }
    return [$status, $h, $raw === '' ? null : json_decode($raw, true), $raw];
};

$step = function (string $title, int $expected, array $result, array $show = []) use (&$log, &$fail): array {
    [$status, $headers, $json, $raw] = $result;
    $ok = $status === $expected;
    $fail += $ok ? 0 : 1;
    $log .= sprintf("## %s — expect %d, got %d  [%s]\n", $title, $expected, $status, $ok ? 'PASS' : 'FAIL');
    foreach (['Idempotent-Replayed', 'X-Request-Id'] as $hn) {
        if (isset($headers[$hn])) {
            $log .= "$hn: {$headers[$hn]}\n";
        }
    }
    $log .= 'Response: ' . ($raw === '' ? '(empty)' : json_encode($json, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)) . "\n\n";
    return is_array($json) ? $json : [];
};

$member = function (string $name, bool $verify = true) use ($call, $pdo): array {
    [$s, , $j] = $call('POST', '/api/v1/auth/register', [
        'FullName' => $name, 'Phone' => '+23481' . random_int(10000000, 99999999),
        'Email' => 'p3+' . bin2hex(random_bytes(3)) . '@example.com', 'GovIdType' => 'NIN',
        'GovIdNumber' => (string) random_int(10000000000, 99999999999), 'Password' => 'SecurePass1!', 'PasswordConfirmation' => 'SecurePass1!',
    ]);
    if ($s !== 201) {
        fwrite(STDERR, "Register failed ($s) — rate limit? Wait a minute and retry.\n");
        exit(2);
    }
    if ($verify) {
        $pdo->prepare("UPDATE personal_identity SET KycStatus = 'VERIFIED' WHERE Uuid = ?")->execute([$j['data']['PersonalIdentity']['Uuid']]);
    }
    return ['token' => $j['data']['AccessToken'], 'uuid' => $j['data']['PersonalIdentity']['Uuid'], 'name' => $name];
};
$create = fn(array $m, array $body, ?string $key = null) => $call('POST', '/api/v1/board-contributions', $body, $m['token'],
    ['Idempotency-Key' => $key ?? Random::uuid()]);

$log .= "> Setup: members are registered through the API; KYC is set to VERIFIED directly in the DB\n"
      . "> (the admin KYC endpoint arrives in Phase 5). Access tokens are not printed.\n\n";

$pending = $member('Pending Member', false);
$step('1. KYC PENDING cannot create a Board Contribution', 403, $create($pending, ['PaymentMethod' => 'CASH']));

$ada = $member('Ada Referrer');
$step('2. Missing Idempotency-Key', 422, $call('POST', '/api/v1/board-contributions', ['PaymentMethod' => 'CASH'], $ada['token']));
$root = $step('3. Create (BANK_TRANSFER, no referral) → root BC', 201,
    $create($ada, ['PaymentMethod' => 'BANK_TRANSFER', 'PaymentReference' => 'TRX-' . random_int(100000, 999999)]))['data'] ?? [];

$chi = $member('Chi Referred');
$key = Random::uuid();
$body = ['PaymentMethod' => 'CASH', 'ReferralCode' => strtolower($root['ReferralCode'] ?? '')];
$first = $step('4. Create with referral code (lower-case accepted)', 201, $create($chi, $body, $key));
$second = $step('5. Same Idempotency-Key + same body → replay (nothing new created)', 201, $create($chi, $body, $key));
$same = ($first['data']['Uuid'] ?? 'x') === ($second['data']['Uuid'] ?? 'y');
$fail += $same ? 0 : 1;
$log .= '   Replay returned the same Uuid: ' . ($same ? 'yes [PASS]' : 'NO [FAIL]') . "\n\n";
$step('6. Same Idempotency-Key + different body → 409', 409, $create($chi, ['PaymentMethod' => 'BANK_TRANSFER', 'PaymentReference' => 'TRX-1'], $key));
$step('7. Own referral code → 422', 422, $create($ada, ['PaymentMethod' => 'CASH', 'ReferralCode' => $root['ReferralCode'] ?? '']));

$view = $step("8. Referrer's BC: HasReferred=true, LeftChild=Chi's BC", 200, $call('GET', '/api/v1/board-contributions/' . ($root['Uuid'] ?? ''), null, $ada['token']));
$ok = ($view['data']['HasReferred'] ?? false) === true && ($view['data']['LeftChild']['Uuid'] ?? '') === ($first['data']['Uuid'] ?? '-');
$fail += $ok ? 0 : 1;
$log .= '   HasReferred + LeftChild verified: ' . ($ok ? 'yes [PASS]' : 'NO [FAIL]') . "\n\n";

$step('9. Status endpoint (ContributionStatus + ReinsertionStatus)', 200, $call('GET', '/api/v1/board-contributions/' . ($root['Uuid'] ?? '') . '/status', null, $ada['token']));
$step("10. Another member's BC → 404", 404, $call('GET', '/api/v1/board-contributions/' . ($root['Uuid'] ?? ''), null, $chi['token']));

// Placement: 5 more people use Ada's code -> fills root, then spills breadth-first.
$names = ['Dayo', 'Efe', 'Femi', 'Gbenga', 'Halima'];
foreach ($names as $n) {
    $m = $member("$n Spill");
    [$s] = $create($m, ['PaymentMethod' => 'CASH', 'ReferralCode' => $root['ReferralCode'] ?? '']);
    $fail += $s === 201 ? 0 : 1;
}
$log .= "## 11. Five more referrals with Ada's code → all 201 (tree below)\n\n";
$step('12. My Board Contributions (list + meta)', 200, $call('GET', '/api/v1/me/board-contributions?per_page=5', null, $ada['token']));

$log .= ($fail === 0 ? 'ALL STEPS PASS' : "$fail STEP(S) FAILED") . "\n";
file_put_contents("$out/http_transcript.txt", $log);

// Placement tree + DB side-effects for the root
$tree = "# Phase 3 placement evidence — tree under Ada's root BC (" . ($root['ReferralCode'] ?? '?') . ")\n"
      . "# Rule: under the referrer while it has < 2 children, then leftmost open slot breadth-first;\n"
      . "#       never directly under / beside a BC of the same person.\n\n";
$render = function (?int $id, string $prefix, string $label) use (&$render, $pdo): string {
    if ($id === null) {
        return "$prefix$label (empty)\n";
    }
    $q = $pdo->prepare('SELECT b.Id, b.ReferralCode, b.LeftChildBcId, b.RightChildBcId, b.TotalPartnersUnder, b.HasReferred, p.FullName
                          FROM board_contribution b JOIN personal_identity p ON p.Id = b.PersonalIdentityId WHERE b.Id = ?');
    $q->execute([$id]);
    $r = $q->fetch();
    $s = sprintf("%s%s %s [%s] TotalPartnersUnder=%d HasReferred=%d\n", $prefix, $label, $r['FullName'], $r['ReferralCode'], $r['TotalPartnersUnder'], $r['HasReferred']);
    if ($r['LeftChildBcId'] !== null || $r['RightChildBcId'] !== null) {
        $s .= $render($r['LeftChildBcId'] === null ? null : (int) $r['LeftChildBcId'], $prefix . '    ', 'L:');
        $s .= $render($r['RightChildBcId'] === null ? null : (int) $r['RightChildBcId'], $prefix . '    ', 'R:');
    }
    return $s;
};
$rootId = (int) $pdo->query('SELECT Id FROM board_contribution WHERE Uuid = ' . $pdo->quote($root['Uuid'] ?? ''))->fetchColumn();
$tree .= $render($rootId, '', 'ROOT');
$q = $pdo->prepare('SELECT COUNT(*) FROM referral_event WHERE ReferrerBcId = ?');
$q->execute([$rootId]);
$tree .= "\nreferral_event rows with ReferrerBcId = root: " . $q->fetchColumn() . "\n";
$q = $pdo->prepare("SELECT Action, COUNT(*) AS N FROM audit_log WHERE Action IN ('BC_CREATED','BC_PLACED') AND CreatedAt >= NOW() - INTERVAL 10 MINUTE GROUP BY Action");
$q->execute();
$tree .= 'audit_log (last 10 min): ' . json_encode($q->fetchAll(PDO::FETCH_KEY_PAIR)) . "\n";
file_put_contents("$out/placement_tree.txt", $tree);

fwrite(STDOUT, ($fail === 0 ? 'PHASE 3 HTTP EVIDENCE: PASS' : "PHASE 3 HTTP EVIDENCE: FAIL ($fail)") . "\nWritten to evidence/phase3/\n");
exit($fail === 0 ? 0 : 1);
