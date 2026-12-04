<?php
declare(strict_types=1);

/**
 * Phase 3B — Evidence Gate: the contribution pay-in gate over real HTTP.
 *
 * Runs against a server started with the pay-in SIMULATOR (no real provider, no real keys; local only):
 *
 *   set the variables below in one shell, then
 *   php -S localhost:8091 -t public bin/dev-router.php        (server)
 *   php bin/phase3b-evidence.php http://localhost:8091         (this script, same variables)
 *
 *   APP_ENV=local  DB_DATABASE=<throw-away DB>  PAYMENT_GATE=PAYMENT_INTENT  QUEUE_DRIVER=sync
 *   PAYIN_HTTP_SIMULATOR=1  PAYIN_SIMULATOR_STORE=<json file>  PAYSTACK_SECRET_KEY=sk_test_<anything>
 *   FLUTTERWAVE_SECRET_KEY=FLWSECK_TEST-<anything>  FLUTTERWAVE_SECRET_HASH=<anything>
 *
 * The script signs webhooks with the same test secret the server uses (exactly as Paystack / Flutterwave sign
 * them) and moves simulated transactions with the shared store file. KYC is set to VERIFIED and the fee settings
 * are set directly in the DB (the admin endpoints for both are covered by the PHPUnit suite). Tokens are not printed.
 * Writes ../evidence/phase3b/http_transcript.txt and db_rows.txt. Exit 0 only if every check passes.
 */

use Adashe\Infrastructure\Clock\SystemClock;
use Adashe\Infrastructure\Config\Config;
use Adashe\Infrastructure\Database\ConnectionFactory;
use Adashe\Infrastructure\Payment\SimulatedPayInTransport;
use Adashe\Infrastructure\Security\Random;

require dirname(__DIR__) . '/vendor/autoload.php';

$base = rtrim($argv[1] ?? 'http://localhost:8091', '/');
$out = dirname(__DIR__, 2) . '/evidence/phase3b';
@mkdir($out, 0775, true);
$config = Config::fromEnvironment(dirname(__DIR__) . '/.env');
$pdo = ConnectionFactory::create($config);
$secret = $config->optional('PAYSTACK_SECRET_KEY');
$flwHash = $config->optional('FLUTTERWAVE_SECRET_HASH');
$store = $config->optional('PAYIN_SIMULATOR_STORE');
if ($secret === '' || $store === '' || $flwHash === '' || !str_ends_with((string) $pdo->query('SELECT DATABASE()')->fetchColumn(), '_evidence')) {
    fwrite(STDERR, "Set PAYSTACK_SECRET_KEY, FLUTTERWAVE_SECRET_HASH, PAYIN_SIMULATOR_STORE and a DB_DATABASE ending in _evidence (see the header).\n");
    exit(2);
}
$sim = new SimulatedPayInTransport(new SystemClock(), $store);

$log = '# Phase 3B HTTP evidence — ' . gmdate('Y-m-d\TH:i\Z') . " — $base — DB " . $pdo->query('SELECT DATABASE()')->fetchColumn() . "\n\n"
    . "> Setup: members register through the API; KYC is set to VERIFIED in the DB (admin KYC endpoint: Phase 5 tests).\n"
    . "> Providers are the local SIMULATOR (APP_ENV=local); webhooks are signed exactly as Paystack / Flutterwave sign them.\n"
    . "> Access tokens and the test secret are never printed.\n\n";
$fail = 0;
$startBc = (int) $pdo->query('SELECT COALESCE(MAX(Id), 0) FROM board_contribution')->fetchColumn();
$startIntent = (int) $pdo->query('SELECT COALESCE(MAX(Id), 0) FROM payment_intent')->fetchColumn();
$startAudit = (int) $pdo->query('SELECT COALESCE(MAX(Id), 0) FROM audit_log')->fetchColumn();

/** @return array{int,array<string,string>,mixed,string} */
$call = function (string $method, string $path, array|string|null $body = null, ?string $bearer = null, array $extra = []) use ($base): array {
    $headers = ['Accept: application/json', 'Content-Type: application/json'];
    if ($bearer !== null) {
        $headers[] = 'Authorization: Bearer ' . $bearer;
    }
    foreach ($extra as $k => $v) {
        $headers[] = "$k: $v";
    }
    $content = $body === null ? '' : (is_string($body) ? $body : json_encode($body));
    $ctx = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $headers),
        'ignore_errors' => true, 'timeout' => 30, 'content' => $content]]);
    $raw = @file_get_contents($base . $path, false, $ctx);
    if ($raw === false) {
        fwrite(STDERR, "Cannot reach $base — is the server running?\n");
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
$step = function (string $title, int $expected, array $result) use (&$log, &$fail): array {
    [$status, $headers, $json] = $result;
    $ok = $status === $expected;
    $fail += $ok ? 0 : 1;
    $log .= sprintf("## %s — expect %d, got %d  [%s]\n", $title, $expected, $status, $ok ? 'PASS' : 'FAIL');
    if (isset($headers['Idempotent-Replayed'])) {
        $log .= "Idempotent-Replayed: {$headers['Idempotent-Replayed']}\n";
    }
    $log .= 'Response: ' . json_encode($json, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n\n";
    return is_array($json) ? $json : [];
};
$check = function (string $label, bool $ok) use (&$log, &$fail): void {
    $fail += $ok ? 0 : 1;
    $log .= "   $label: " . ($ok ? 'yes [PASS]' : 'NO [FAIL]') . "\n\n";
};
$q = function (string $sql, array $p = []) use ($pdo): mixed {
    $st = $pdo->prepare($sql);
    $st->execute($p);
    return $st->fetchColumn();
};
$member = function (string $name, bool $verify = true) use ($call, $pdo): array {
    [$s, , $j] = $call('POST', '/api/v1/auth/register', [
        'FullName' => $name, 'Phone' => '+23481' . random_int(10000000, 99999999),
        'Email' => 'p3b+' . bin2hex(random_bytes(3)) . '@example.com', 'GovIdType' => 'NIN',
        'GovIdNumber' => (string) random_int(10000000000, 99999999999), 'Password' => 'SecurePass1!', 'PasswordConfirmation' => 'SecurePass1!',
    ]);
    if ($s !== 201) {
        fwrite(STDERR, "Register failed ($s) — rate limit? Wait a minute and retry.\n");
        exit(2);
    }
    if ($verify) {
        $pdo->prepare("UPDATE personal_identity SET KycStatus = 'VERIFIED' WHERE Uuid = ?")->execute([$j['data']['PersonalIdentity']['Uuid']]);
    }
    $id = (int) $pdo->query('SELECT Id FROM personal_identity WHERE Uuid = ' . $pdo->quote($j['data']['PersonalIdentity']['Uuid']))->fetchColumn();
    return ['token' => $j['data']['AccessToken'], 'id' => $id, 'name' => $name];
};
$initiate = fn(array $m, array $body, ?string $key = null) => $call('POST', '/api/v1/payments/contribution/initiate',
    $body + ['IdempotencyKey' => $key ?? Random::uuid()], $m['token']);
$paystackHook = function (array $intent, ?string $amount = null) use ($secret): array {
    $raw = json_encode(['event' => 'charge.success', 'data' => ['status' => 'success', 'reference' => $intent['ProviderReference'],
        'amount' => (int) round((float) ($amount ?? $intent['TotalAmount']) * 100), 'currency' => 'NGN',
        'paid_at' => gmdate('Y-m-d\TH:i:s.000\Z'), 'channel' => 'card']], JSON_UNESCAPED_SLASHES);
    return [$raw, ['x-paystack-signature' => hash_hmac('sha512', $raw, $secret)]];
};
$setSetting = fn(string $k, string $v) => $pdo->prepare('UPDATE system_setting SET SettingValue = ? WHERE SettingKey = ?')->execute([$v, $k]);
$bcCount = fn(array $m) => (int) $q('SELECT COUNT(*) FROM board_contribution WHERE PersonalIdentityId = ?', [$m['id']]);

foreach (['CONTRIBUTION_PROCESSING_FEE_FIXED' => '0.00', 'CONTRIBUTION_PROCESSING_FEE_PERCENT' => '0.00', 'CONTRIBUTION_FEE_ABSORBED' => 'false'] as $k => $v) {
    $setSetting($k, $v);
}

// ---------------------------------------------------------------- 1. gates before paying
$pending = $member('Pending Member', false);
$step('1. KYC PENDING cannot start a contribution payment', 403, $initiate($pending, ['Provider' => 'paystack']));

$ada = $member('Ada Payer');
$q0 = $step('2. Quote with no fees configured: 5000 + 0 = 5000', 200, $call('POST', '/api/v1/payments/contribution/quote', null, $ada['token']));
$check('BaseAmount 5000, FeeAmount 0, TotalAmount 5000', [$q0['data']['BaseAmount'] ?? 0, $q0['data']['FeeAmount'] ?? -1, $q0['data']['TotalAmount'] ?? 0] == [5000, 0, 5000]);
$setSetting('CONTRIBUTION_PROCESSING_FEE_FIXED', '50.00');
$setSetting('CONTRIBUTION_PROCESSING_FEE_PERCENT', '1.5');
$log .= "> Fee settings set in the DB: CONTRIBUTION_PROCESSING_FEE_FIXED=50.00, CONTRIBUTION_PROCESSING_FEE_PERCENT=1.5\n\n";
$q1 = $step('3. Quote after the fee change: 5000 + (50 + 1.5% of 5000) = 5125', 200, $call('POST', '/api/v1/payments/contribution/quote', null, $ada['token']));
$check('FeeAmount 125, TotalAmount 5125, FeeBreakdown has 2 lines', ($q1['data']['FeeAmount'] ?? 0) == 125 && ($q1['data']['TotalAmount'] ?? 0) == 5125
    && count($q1['data']['FeeBreakdown'] ?? []) === 2);

$step('4. Unpaid: POST /board-contributions with a self-declared CASH payment is refused', 422,
    $call('POST', '/api/v1/board-contributions', ['PaymentMethod' => 'CASH'], $ada['token'], ['Idempotency-Key' => Random::uuid()]));
$check('Ada has no Board Contribution', $bcCount($ada) === 0);

// ---------------------------------------------------------------- 2. initiate → webhook → BC
$key = Random::uuid();
$i = $step('5. Initiate Paystack card payment', 201, $initiate($ada, ['Provider' => 'paystack', 'Method' => 'card'], $key))['data'] ?? [];
$check('PENDING intent with a hosted CheckoutUrl, TotalAmount 5125, still no BC', ($i['Status'] ?? '') === 'PENDING'
    && str_starts_with((string) ($i['CheckoutUrl'] ?? ''), 'https://') && ($i['TotalAmount'] ?? 0) == 5125 && $bcCount($ada) === 0);
$step('6. Same IdempotencyKey + same request → the same intent (replay)', 200, $initiate($ada, ['Provider' => 'paystack', 'Method' => 'card'], $key));
$step('7. Same IdempotencyKey + different request → 409', 409, $initiate($ada, ['Provider' => 'flutterwave'], $key));

[$raw, $sig] = $paystackHook($i);
$step('8. Webhook with a forged signature → 401, nothing changes', 401,
    $call('POST', '/api/v1/webhooks/payin/paystack', $raw, null, ['x-paystack-signature' => hash_hmac('sha512', $raw, 'sk_test_attacker')]));
$check('intent still PENDING, no BC', $q('SELECT Status FROM payment_intent WHERE Uuid = ?', [$i['PaymentIntentUuid'] ?? '']) === 'PENDING' && $bcCount($ada) === 0);
$step('9. Signed Paystack charge.success webhook (simulated payment) → SUCCESS', 200, $call('POST', '/api/v1/webhooks/payin/paystack', $raw, null, $sig));
$check('Ada now has exactly 1 ACTIVE, placed Board Contribution', $bcCount($ada) === 1
    && (int) $q("SELECT COUNT(*) FROM board_contribution b JOIN placement_log p ON p.BoardContributionId = b.Id WHERE b.PersonalIdentityId = ? AND b.Status = 'ACTIVE'", [$ada['id']]) === 1);
$step('10. Duplicate webhook delivery #2 → 200, idempotent', 200, $call('POST', '/api/v1/webhooks/payin/paystack', $raw, null, $sig));
$step('11. Duplicate webhook delivery #3 → 200, idempotent', 200, $call('POST', '/api/v1/webhooks/payin/paystack', $raw, null, $sig));
$adaIntentId = (int) $q('SELECT Id FROM payment_intent WHERE Uuid = ?', [$i['PaymentIntentUuid'] ?? '']);
$check('still 1 BC, 1 contribution_payment, 3 ledger rows (pay-in, fee, settlement), 1 PAYMENT_SUCCEEDED', $bcCount($ada) === 1
    && (int) $q('SELECT COUNT(*) FROM contribution_payment WHERE PersonalIdentityId = ?', [$ada['id']]) === 1
    && (int) $q("SELECT COUNT(*) FROM ledger_entry WHERE ReferenceType = 'PAYMENT_INTENT' AND ReferenceId = ?", [$adaIntentId]) === 3
    && (int) $q("SELECT COUNT(*) FROM audit_log WHERE Action = 'PAYMENT_SUCCEEDED' AND EntityId = ?", [$adaIntentId]) === 1);
$shown = $step('12. GET the intent: SUCCESS, linked to the new BC', 200, $call('GET', '/api/v1/payments/intents/' . ($i['PaymentIntentUuid'] ?? ''), null, $ada['token']));
$adaBc = $step("13. Ada's Board Contribution", 200, $call('GET', '/api/v1/board-contributions/' . ($shown['data']['BoardContributionUuid'] ?? 'x'), null, $ada['token']))['data'] ?? [];

// ---------------------------------------------------------------- 3. referral + Flutterwave + verify
$chi = $member('Chi Referred');
$step('14. Initiate with an unknown referral code → 400 before any payment', 400, $initiate($chi, ['Provider' => 'flutterwave', 'ReferralCode' => 'NOSUCHCODE']));
$ci = $step("15. Initiate Flutterwave bank_transfer with Ada's referral code", 201,
    $initiate($chi, ['Provider' => 'flutterwave', 'Method' => 'bank_transfer', 'ReferralCode' => $adaBc['ReferralCode'] ?? '']))['data'] ?? [];
$v1 = $step('16. Verify while the provider still says pending → PENDING, no BC', 200,
    $call('POST', '/api/v1/payments/intents/' . ($ci['PaymentIntentUuid'] ?? '') . '/verify', null, $chi['token']));
$check('PENDING and Chi has no BC', ($v1['data']['Status'] ?? '') === 'PENDING' && $bcCount($chi) === 0);
$sim->settle((string) ($ci['ProviderReference'] ?? ''));
$log .= "> Simulated Flutterwave transaction marked successful at the provider.\n\n";
$v2 = $step('17. Verify again → the provider confirms → SUCCESS + BC', 200,
    $call('POST', '/api/v1/payments/intents/' . ($ci['PaymentIntentUuid'] ?? '') . '/verify', null, $chi['token']));
$chiBc = $pdo->query('SELECT * FROM board_contribution WHERE PersonalIdentityId = ' . $chi['id'])->fetch() ?: [];
$check("Chi's BC is under Ada (ReferredBy = PlacementParent = Ada's BC) and Ada's BC has HasReferred = 1",
    ($v2['data']['Status'] ?? '') === 'SUCCESS' && (int) ($chiBc['ReferredByBcId'] ?? 0) === (int) $q('SELECT Id FROM board_contribution WHERE Uuid = ?', [$adaBc['Uuid'] ?? ''])
    && (int) ($chiBc['UplineBcId'] ?? 0) === (int) ($chiBc['ReferredByBcId'] ?? -1)
    && (string) $q('SELECT HasReferred FROM board_contribution WHERE Uuid = ?', [$adaBc['Uuid'] ?? '']) === '1');
$fw = json_encode(['event' => 'charge.completed', 'data' => ['tx_ref' => $ci['ProviderReference'] ?? '', 'status' => 'successful']]);
$step('18. Late Flutterwave webhook (verif-hash) after verify → 200, nothing new', 200,
    $call('POST', '/api/v1/webhooks/payin/flutterwave', $fw, null, ['verif-hash' => $flwHash]));
$check('Chi still has exactly 1 BC', $bcCount($chi) === 1);

// ---------------------------------------------------------------- 4. refused payments
$dan = $member('Dan Underpaid');
$di = $step('19. Initiate (Paystack)', 201, $initiate($dan, ['Provider' => 'paystack']))['data'] ?? [];
[$rawLow, $sigLow] = $paystackHook($di, '100.00');
$low = $step('20. Signed webhook for the WRONG amount (₦100) → FAILED (AMOUNT_MISMATCH), no BC', 200, $call('POST', '/api/v1/webhooks/payin/paystack', $rawLow, null, $sigLow));
$check('FAILED / AMOUNT_MISMATCH, Dan has no BC', ($low['data']['Status'] ?? '') === 'FAILED'
    && $q('SELECT FailureReason FROM payment_intent WHERE Uuid = ?', [$di['PaymentIntentUuid'] ?? '']) === 'AMOUNT_MISMATCH' && $bcCount($dan) === 0);
$step('21. Dan still cannot self-declare a payment', 422,
    $call('POST', '/api/v1/board-contributions', ['PaymentMethod' => 'BANK_TRANSFER', 'PaymentReference' => 'TRX-DAN-1'], $dan['token'], ['Idempotency-Key' => Random::uuid()]));

// ---------------------------------------------------------------- DB invariants
$inv = [
    'BCs created in this run without a CONFIRMED contribution_payment from a SUCCESS payment_intent' => (int) $q(
        "SELECT COUNT(*) FROM board_contribution b WHERE b.Id > ? AND NOT EXISTS (SELECT 1 FROM contribution_payment cp
            JOIN payment_intent pi ON pi.Id = cp.PaymentIntentId AND pi.Status = 'SUCCESS' AND pi.BoardContributionId = b.Id
          WHERE cp.BoardContributionId = b.Id AND cp.Status = 'CONFIRMED')", [$startBc]),
    'intents of this run that are not SUCCESS but have a BC' => (int) $q(
        "SELECT COUNT(*) FROM payment_intent WHERE Id > ? AND Status <> 'SUCCESS' AND BoardContributionId IS NOT NULL", [$startIntent]),
    'SUCCESS intents whose CONTRIBUTION_PAYIN credit count is not exactly 1' => (int) $q(
        "SELECT COUNT(*) FROM payment_intent p WHERE p.Id > ? AND p.Status = 'SUCCESS' AND (SELECT COUNT(*) FROM ledger_entry l
           WHERE l.ReferenceType = 'PAYMENT_INTENT' AND l.ReferenceId = p.Id AND l.TxnType = 'CONTRIBUTION_PAYIN') <> 1", [$startIntent]),
    'members of this run whose pay-in ledger balance is not 0 after their BC was created' => (int) $q(
        "SELECT COUNT(*) FROM payment_intent p WHERE p.Id > ? AND p.BoardContributionId IS NOT NULL AND (SELECT BalanceAfter FROM ledger_entry l
           WHERE l.OwnerType = 'PERSONAL_IDENTITY' AND l.OwnerId = p.PersonalIdentityId ORDER BY l.Id DESC LIMIT 1) <> 0", [$startIntent]),
    'members with an unpaid / failed intent who got a BC' => (int) $q(
        "SELECT COUNT(*) FROM payment_intent p WHERE p.Id > ? AND p.Status IN ('PENDING','FAILED','EXPIRED')
           AND EXISTS (SELECT 1 FROM board_contribution b WHERE b.PersonalIdentityId = p.PersonalIdentityId)
           AND NOT EXISTS (SELECT 1 FROM payment_intent s WHERE s.PersonalIdentityId = p.PersonalIdentityId AND s.Status = 'SUCCESS')", [$startIntent]),
];
$log .= "## DB invariants (all must be 0)\n";
foreach ($inv as $label => $n) {
    $fail += $n === 0 ? 0 : 1;
    $log .= sprintf("   %-110s %d  [%s]\n", $label, $n, $n === 0 ? 'PASS' : 'FAIL');
}

// ---------------------------------------------------------------- DB rows
$dump = function (string $title, string $sql, array $p = []) use ($pdo): string {
    $st = $pdo->prepare($sql);
    $st->execute($p);
    $rows = $st->fetchAll();
    $s = "## $title (" . count($rows) . " rows)\n";
    if ($rows !== []) {
        $cols = array_keys($rows[0]);
        $s .= implode(' | ', $cols) . "\n";
        foreach ($rows as $r) {
            $s .= implode(' | ', array_map(fn($v) => $v === null ? 'NULL' : (string) $v, $r)) . "\n";
        }
    }
    return $s . "\n";
};
$rows = '# Phase 3B DB rows written by bin/phase3b-evidence.php — ' . gmdate('Y-m-d\TH:i\Z') . "\n\n"
    . $dump('payment_intent', "SELECT Id, PersonalIdentityId AS Member, Provider, Method, Amount, FeeAmount, TotalAmount, Status, FailureReason,
            BoardContributionId AS BcId, ExpiresAt, CompletedAt FROM payment_intent WHERE Id > ? ORDER BY Id", [$startIntent])
    . $dump('ledger_entry (pay-in references of this run)', "SELECT l.Id, l.OwnerId AS Member, l.Direction, l.TxnType, l.Amount, l.FeeAmount, l.NetAmount,
            l.BalanceAfter, l.ReferenceType, l.ReferenceId FROM ledger_entry l WHERE l.ReferenceType = 'PAYMENT_INTENT' AND l.ReferenceId > ? ORDER BY l.Id", [$startIntent])
    . $dump('contribution_payment', "SELECT cp.Id, cp.BoardContributionId AS BcId, cp.PersonalIdentityId AS Member, cp.Amount, cp.PaymentMethod, cp.Status,
            cp.PaymentIntentId FROM contribution_payment cp WHERE cp.BoardContributionId > ? ORDER BY cp.Id", [$startBc])
    . $dump('board_contribution + placement', "SELECT b.Id, b.PersonalIdentityId AS Member, b.Status, b.ContributionStatus, b.ReferralCode, b.ReferredByBcId,
            b.UplineBcId AS PlacementParentBcId, b.HasReferred, p.Mode, p.Side FROM board_contribution b LEFT JOIN placement_log p ON p.BoardContributionId = b.Id
            WHERE b.Id > ? ORDER BY b.Id", [$startBc])
    . $dump('audit_log actions of this run', "SELECT Action, ActorType, COUNT(*) AS N FROM audit_log WHERE Id > ? AND (Action LIKE 'PAYMENT%'
            OR Action IN ('BC_CREATED','PLACEMENT','REFERRAL_ASSIGNED','SPILLOVER')) GROUP BY Action, ActorType ORDER BY Action", [$startAudit])
    . $dump('notification templates queued in this run', "SELECT TemplateKey, Status, COUNT(*) AS N FROM notification WHERE PersonalIdentityId IN (?, ?, ?)
            GROUP BY TemplateKey, Status ORDER BY TemplateKey", [$ada['id'], $chi['id'], $dan['id']]);

foreach (['CONTRIBUTION_PROCESSING_FEE_FIXED' => '0.00', 'CONTRIBUTION_PROCESSING_FEE_PERCENT' => '0.00'] as $k => $v) {
    $setSetting($k, $v);
}
$log .= "\n" . ($fail === 0 ? 'PHASE 3B HTTP EVIDENCE: PASS' : "PHASE 3B HTTP EVIDENCE: FAIL ($fail)") . "\n";
file_put_contents("$out/http_transcript.txt", $log);
file_put_contents("$out/db_rows.txt", $rows);
fwrite(STDOUT, ($fail === 0 ? 'PASS' : "FAIL ($fail)") . " — written to $out\n");
exit($fail === 0 ? 0 : 1);
