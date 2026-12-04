<?php
declare(strict_types=1);

/**
 * Black-box E2E acceptance journey over real HTTP (Phase 9 deliverable 1) — no framework, no database access.
 *
 *   E2E_BASE_URL=http://localhost:8080 E2E_SUPER_EMAIL=… E2E_SUPER_PASSWORD=… E2E_ALLOW_WRITES=1 \
 *     php bin/e2e-journey.php [--json=path]
 *
 * WRITES REAL DATA (3 staff users, 1 member, 1 Board Contribution, payouts): run it against a throwaway / pilot-rehearsal
 * database only, never production. E2E_ALLOW_WRITES=1 is required.
 *
 * Journey: Super Admin invites IDENTITY_OFFICER / NETWORK_ADMIN / TREASURER (first-login password change) → member
 * registers (PENDING, BC refused) → KYC approved → BC created (idempotent) → force-advance L2…L9 → reinsertion:
 * wallet +370000 exactly once, L9 375000 − 5000, new cycle-2 BC → L3 paid by the treasurer → audit trail visible.
 * Exit code 0 = every check passed.
 */

$base = rtrim((string) getenv('E2E_BASE_URL') ?: 'http://localhost:8080', '/');
$email = (string) getenv('E2E_SUPER_EMAIL');
$password = (string) getenv('E2E_SUPER_PASSWORD');
$json = null;
foreach (array_slice($argv, 1) as $a) {
    if (str_starts_with($a, '--json=')) {
        $json = substr($a, 7);
    }
}
if (getenv('E2E_ALLOW_WRITES') !== '1' || $email === '' || $password === '') {
    fwrite(STDERR, "Set E2E_SUPER_EMAIL, E2E_SUPER_PASSWORD and E2E_ALLOW_WRITES=1 (writes data — throwaway database only).\n");
    exit(2);
}

$checks = [];
$facts = [];
$started = microtime(true);
$requests = 0;

/** @return array{status:int,json:mixed,headers:array<string,string>} */
function http(string $method, string $path, mixed $body = null, ?string $token = null, array $headers = []): array
{
    global $base, $requests;
    $requests++;
    $h = ['Accept: application/json', 'User-Agent: adashe-e2e-journey/1'];
    if ($token !== null) {
        $h[] = "Authorization: Bearer $token";
    }
    foreach ($headers as $k => $v) {
        $h[] = "$k: $v";
    }
    $opts = ['method' => $method, 'ignore_errors' => true, 'timeout' => 120, 'header' => ''];
    if ($body !== null) {
        $h[] = 'Content-Type: application/json';
        $opts['content'] = json_encode($body, JSON_THROW_ON_ERROR);
    }
    $opts['header'] = implode("\r\n", $h);
    $raw = @file_get_contents($base . $path, false, stream_context_create(['http' => $opts]));
    $respHeaders = [];
    $status = 0;
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
            $status = (int) $m[1];
            $respHeaders = [];
        } elseif (str_contains($line, ':')) {
            [$k, $v] = explode(':', $line, 2);
            $respHeaders[strtolower(trim($k))] = trim($v);
        }
    }
    return ['status' => $status, 'json' => $raw === false || $raw === '' ? null : json_decode($raw, true), 'headers' => $respHeaders];
}

function check(string $label, bool $ok, string $detail = ''): void
{
    global $checks;
    $checks[] = ['check' => $label, 'result' => $ok ? 'PASS' : 'FAIL', 'detail' => $detail];
    printf("%s  %s%s\n", $ok ? 'PASS' : 'FAIL', $label, $detail !== '' ? "  — $detail" : '');
}

function money(mixed $v): string
{
    return number_format((float) $v, 2, '.', '');
}

function uuid4(): string
{
    $b = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
}

function finish(int $code): never
{
    global $checks, $facts, $json, $base, $started, $requests;
    $pass = count(array_filter($checks, fn($c) => $c['result'] === 'PASS'));
    $out = ['harness' => 'bin/e2e-journey.php (black-box HTTP)', 'base_url' => $base, 'ran_at' => gmdate('Y-m-d\TH:i:s\Z'),
        'http_requests' => $requests, 'seconds' => round(microtime(true) - $started, 1), 'passed' => $pass, 'total' => count($checks),
        'result' => $code === 0 ? 'PASS' : 'FAIL', 'facts' => $facts, 'checks' => $checks];
    if ($json !== null) {
        @mkdir(dirname($json), 0775, true);
        file_put_contents($json, json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
    printf("\n%s — %d/%d checks, %d HTTP requests, %.1f s\n", $out['result'], $pass, count($checks), $requests, $out['seconds']);
    exit($code);
}

function must(string $label, bool $ok, string $detail = ''): void
{
    check($label, $ok, $detail);
    if (!$ok) {
        finish(1);
    }
}

// ---------------------------------------------------------------- 0. reachability
$h = http('GET', '/api/v1/health');
must('API healthy', $h['status'] === 200 && ($h['json']['status'] ?? '') === 'ok', "HTTP {$h['status']}, version " . ($h['json']['version'] ?? '?'));
$facts['API version'] = $h['json']['version'] ?? '?';

// ---------------------------------------------------------------- 1. staff
$sa = http('POST', '/api/v1/admin/auth/login', ['Email' => $email, 'Password' => $password]);
must('Super Admin login', $sa['status'] === 200, "HTTP {$sa['status']}");
$saToken = $sa['json']['data']['AccessToken'];
$staff = [];
foreach (['IDENTITY_OFFICER', 'NETWORK_ADMIN', 'TREASURER'] as $role) {
    $addr = strtolower($role) . '.' . bin2hex(random_bytes(4)) . '@e2e.test';
    $inv = http('POST', '/api/v1/admin/staff-users', ['FullName' => "E2E $role", 'Email' => $addr, 'Role' => $role], $saToken);
    must("invite $role", $inv['status'] === 201, "HTTP {$inv['status']}");
    $temp = $inv['json']['data']['TemporaryPassword'];
    $first = http('POST', '/api/v1/admin/auth/login', ['Email' => $addr, 'Password' => $temp]);
    $blocked = http('GET', '/api/v1/admin/dashboard', null, $first['json']['data']['AccessToken']);
    check("$role blocked until the temporary password is changed", $blocked['status'] === 403
        && ($blocked['json']['error']['code'] ?? '') === 'PASSWORD_CHANGE_REQUIRED');
    $new = 'E2E-' . bin2hex(random_bytes(8)) . '!a';
    $chg = http('POST', '/api/v1/admin/auth/password', ['CurrentPassword' => $temp, 'Password' => $new, 'PasswordConfirmation' => $new], $first['json']['data']['AccessToken']);
    must("$role changes password", $chg['status'] === 200, "HTTP {$chg['status']}");
    $login = http('POST', '/api/v1/admin/auth/login', ['Email' => $addr, 'Password' => $new]);
    must("$role logs in", $login['status'] === 200);
    $staff[$role] = $login['json']['data']['AccessToken'];
}

// ---------------------------------------------------------------- 2. member + KYC
$phone = '+234' . random_int(7000000000, 9099999999);
$memberPassword = 'Mem-' . bin2hex(random_bytes(6)) . '!A1';
$reg = http('POST', '/api/v1/auth/register', ['FullName' => 'Ebere Journey', 'Phone' => $phone, 'Email' => 'ebere.' . bin2hex(random_bytes(4)) . '@e2e.test',
    'GovIdType' => 'NIN', 'GovIdNumber' => (string) random_int(10000000000, 99999999999), 'Password' => $memberPassword, 'PasswordConfirmation' => $memberPassword]);
must('member registers', $reg['status'] === 201, "HTTP {$reg['status']}");
$member = $reg['json']['data']['AccessToken'];
$piUuid = $reg['json']['data']['PersonalIdentity']['Uuid'];
check('new member is KYC PENDING', $reg['json']['data']['PersonalIdentity']['KycStatus'] === 'PENDING');
$early = http('POST', '/api/v1/board-contributions', ['PaymentMethod' => 'CASH'], $member, ['Idempotency-Key' => uuid4()]);
check('BC refused before KYC', $early['status'] === 403, "HTTP {$early['status']}");
$w0 = http('GET', '/api/v1/me/wallet', null, $member)['json']['data']['Balance'] ?? null;
check('wallet starts at 0.00', money($w0) === '0.00', money($w0));
$denied = http('PATCH', "/api/v1/admin/personal-identities/$piUuid/kyc", ['KycStatus' => 'VERIFIED'], $staff['NETWORK_ADMIN']);
check('NETWORK_ADMIN cannot approve KYC', $denied['status'] === 403);
$kyc = http('PATCH', "/api/v1/admin/personal-identities/$piUuid/kyc", ['KycStatus' => 'VERIFIED'], $staff['IDENTITY_OFFICER']);
must('IDENTITY_OFFICER approves KYC', $kyc['status'] === 200, "HTTP {$kyc['status']}");

// ---------------------------------------------------------------- 3. Board Contribution
$key = uuid4();
$pay = ['PaymentMethod' => 'BANK_TRANSFER', 'PaymentReference' => 'E2E-' . strtoupper(bin2hex(random_bytes(5)))];
$bc = http('POST', '/api/v1/board-contributions', $pay, $member, ['Idempotency-Key' => $key]);
must('member creates a Board Contribution', $bc['status'] === 201, "HTTP {$bc['status']}");
$bcUuid = $bc['json']['data']['Uuid'];
check('new BC at L1 / ACTIVE', $bc['json']['data']['CurrentLevel'] === 'L1' && $bc['json']['data']['Status'] === 'ACTIVE');
$replay = http('POST', '/api/v1/board-contributions', $pay, $member, ['Idempotency-Key' => $key]);
check('idempotent replay returns the same BC', ($replay['json']['data']['Uuid'] ?? '') === $bcUuid && ($replay['headers']['idempotent-replayed'] ?? '') === 'true');
$contrib = http('GET', '/api/v1/me', null, $member)['json']['data']['TotalContributed'] ?? null;
check('contribution recorded: 5000.00', money($contrib) === '5000.00', money($contrib));

// ---------------------------------------------------------------- 4. advance to L9
$denied = http('POST', "/api/v1/admin/board-contributions/$bcUuid/force-advance", ['NewLevel' => 'L2', 'Reason' => 'should be refused'], $staff['TREASURER']);
check('TREASURER cannot force-advance', $denied['status'] === 403);
foreach (['L2', 'L3', 'L4', 'L5', 'L6', 'L7', 'L8', 'L9'] as $level) {
    $r = http('POST', "/api/v1/admin/board-contributions/$bcUuid/force-advance", ['NewLevel' => $level, 'Reason' => "Phase 9 black-box E2E ($level)"], $staff['NETWORK_ADMIN']);
    must("NETWORK_ADMIN advances to $level", $r['status'] === 200, "HTTP {$r['status']}");
}

// ---------------------------------------------------------------- 5. reinsertion, as the member sees it
$w1 = http('GET', '/api/v1/me/wallet', null, $member)['json']['data']['Balance'] ?? null;
check('wallet +370000.00 after reinsertion', money((float) $w1 - (float) $w0) === '370000.00', money($w0) . ' → ' . money($w1));
$tx = array_values(array_filter(http('GET', '/api/v1/me/wallet/transactions?per_page=100', null, $member)['json']['data'] ?? [], fn($t) => $t['Type'] === 'PAYOUT_CREDIT'));
check('exactly one PAYOUT_CREDIT of 370000.00', count($tx) === 1 && money($tx[0]['Amount']) === '370000.00', count($tx) . ' row(s)');
$payouts = array_column(http('GET', '/api/v1/me/payouts?per_page=100', null, $member)['json']['data'] ?? [], null, 'Level');
$l9 = $payouts['L9'] ?? [];
check('L9: gross 375000.00 − fee 5000.00 = net 370000.00, PAID',
    money($l9['GrossAmount'] ?? 0) === '375000.00' && money($l9['ReinsertionFee'] ?? 0) === '5000.00' && money($l9['NetAmount'] ?? 0) === '370000.00' && ($l9['Status'] ?? '') === 'PAID');
check('no L2 bonus (HasReferred = 0)', !isset($payouts['L2']));
$expected = ['L3' => '7500.00', 'L4' => '5000.00', 'L5' => '15000.00', 'L6' => '12500.00', 'L7' => '62500.00', 'L8' => '62500.00'];
$got = [];
foreach ($expected as $lvl => $amt) {
    $got[$lvl] = money($payouts[$lvl]['NetAmount'] ?? 0);
}
check('L3–L8 payouts exactly as the PRD', $got === $expected, json_encode($got));
$boards = http('GET', '/api/v1/me/board-contributions?per_page=10', null, $member)['json']['data'] ?? [];
$old = array_values(array_filter($boards, fn($b) => $b['Uuid'] === $bcUuid))[0] ?? [];
$newBc = array_values(array_filter($boards, fn($b) => $b['Uuid'] !== $bcUuid))[0] ?? [];
check('old BC REINSERTED at L9', ($old['Status'] ?? '') === 'REINSERTED' && ($old['CurrentLevel'] ?? '') === 'L9');
check('new BC: ACTIVE, L1, cycle 2', ($newBc['Status'] ?? '') === 'ACTIVE' && ($newBc['CurrentLevel'] ?? '') === 'L1' && (int) ($newBc['CycleNumber'] ?? 0) === 2);
$st = http('GET', "/api/v1/board-contributions/$bcUuid/status", null, $member)['json']['data'] ?? [];
check('status: COMPLETED_AND_REINSERTED → new BC', ($st['ReinsertionStatus'] ?? '') === 'COMPLETED_AND_REINSERTED' && ($st['ReinsertedToBcUuid'] ?? '') === ($newBc['Uuid'] ?? '-'));

// ---------------------------------------------------------------- 6. treasurer, no double credit
$again = http('POST', '/api/v1/admin/payouts/' . ($l9['Uuid'] ?? 'x') . '/mark-paid', ['PaymentReference' => 'DOUBLE'], $staff['TREASURER']);
check('L9 cannot be marked paid again', $again['status'] === 422, "HTTP {$again['status']}");
http('POST', '/api/v1/admin/payouts/batch-run', ['Levels' => ['L3']], $staff['TREASURER']);
$paid = http('POST', '/api/v1/admin/payouts/' . ($payouts['L3']['Uuid'] ?? 'x') . '/mark-paid', ['PaymentReference' => 'E2E-L3-' . time()], $staff['TREASURER']);
check('TREASURER pays L3', $paid['status'] === 200, "HTTP {$paid['status']}");
$w2 = http('GET', '/api/v1/me/wallet', null, $member)['json']['data']['Balance'] ?? null;
check('wallet 377500.00 (370000 + 7500)', money((float) $w2 - (float) $w0) === '377500.00', money($w2));

// ---------------------------------------------------------------- 7. audit trail (via the admin API)
$trail = [];
foreach (['kyc_verified', 'bc_created', 'force_advanced', 'reinsertion_completed', 'payout_marked_paid'] as $action) {
    $r = http('GET', "/api/v1/admin/audit-logs?action=$action&per_page=100", null, $saToken);
    $trail[$action] = (int) ($r['json']['meta']['total'] ?? 0);
}
check('audit trail present (KYC, BC, force-advance ×8, reinsertion, mark-paid)',
    $trail['kyc_verified'] >= 1 && $trail['bc_created'] >= 1 && $trail['force_advanced'] >= 8 && $trail['reinsertion_completed'] >= 1 && $trail['payout_marked_paid'] >= 1,
    json_encode($trail));

$facts += ['Member wallet before → after' => money($w0) . ' → ' . money($w1) . ' (+' . money((float) $w1 - (float) $w0) . ')',
    'L9 gross / fee / net' => money($l9['GrossAmount'] ?? 0) . ' / ' . money($l9['ReinsertionFee'] ?? 0) . ' / ' . money($l9['NetAmount'] ?? 0),
    'New BC' => ($newBc['Status'] ?? '?') . ' ' . ($newBc['CurrentLevel'] ?? '?') . ', cycle ' . ($newBc['CycleNumber'] ?? '?'),
    'Wallet after L3 paid' => money($w2)];
finish(count(array_filter($checks, fn($c) => $c['result'] === 'FAIL')) === 0 ? 0 : 1);
