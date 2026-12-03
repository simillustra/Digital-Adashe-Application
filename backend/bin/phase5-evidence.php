<?php
declare(strict_types=1);

/**
 * Phase 5 — Evidence Gate.
 *
 *   php bin/phase5-evidence.php        (or: composer evidence:phase5)
 *
 * Runs the Phase 5 gate tests (role matrix, IDOR, OpenAPI contract, admin endpoints) against the *_test
 * database from backend/.env and writes to ../evidence/phase5/:
 *   phpunit_phase5.txt   PHPUnit testdox log
 *   role_matrix.json     every admin route × 7 roles with the status actually returned
 *   role_matrix.md       the same as a readable table
 *   idor.json            the IDOR requests and responses
 *   routes.txt           every routed path with its auth and permission
 * Exit code = PHPUnit's exit code.
 */

use Adashe\Http\Application;
use Adashe\Infrastructure\Config\Config;

require dirname(__DIR__) . '/vendor/autoload.php';

$root = dirname(__DIR__);
$out = dirname($root) . '/evidence/phase5';
@mkdir($out, 0775, true);

$phpunit = is_file("$root/vendor/bin/phpunit") ? "$root/vendor/bin/phpunit" : "$root/vendor/phpunit/phpunit/phpunit";
$filter = 'RoleMatrixTest|IdorTest|OpenApiContractTest|AdminIdentityApiTest|AdminNetworkApiTest|AdminOperationsApiTest|AdminSystemApiTest|AdminPayoutApiTest';
$env = getenv() + ['PHASE5_EVIDENCE_DIR' => $out];
$proc = proc_open([PHP_BINARY, $phpunit, '--colors=never', '--testdox', '--filter', $filter], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $root, $env);
$log = stream_get_contents($pipes[1]);
fclose($pipes[1]);
$code = proc_close($proc);
file_put_contents("$out/phpunit_phase5.txt", '# Phase 5 PHPUnit log — ' . gmdate('Y-m-d\TH:i\Z') . ' — PHP ' . PHP_VERSION . " — exit $code\n\n" . $log);

// role_matrix.md from the JSON the test wrote
if (is_file("$out/role_matrix.json")) {
    $rows = json_decode((string) file_get_contents("$out/role_matrix.json"), true);
    $roles = ['SUPER_ADMIN', 'CEO', 'NETWORK_ADMIN', 'IDENTITY_OFFICER', 'TREASURER', 'RISK_MANAGER', 'MEMBER_WELFARE'];
    $grid = [];
    foreach ($rows as $r) {
        $grid[$r['route'] . ' (`' . $r['permission'] . '`)'][$r['role']] = ($r['allowed'] ? '✔ ' : '✖ ') . $r['status'];
    }
    $md = "# Role matrix — every admin route × every role (generated " . gmdate('Y-m-d H:i') . " UTC)\n\n"
        . "✔ = role holds the permission (any status but 401/403 is a pass: 200/201, or 404/422 for the dummy target); "
        . "✖ = refused (must be 403). Member tokens and no token → 401 on every route.\n\n"
        . '| Route | ' . implode(' | ', $roles) . " |\n|---|" . str_repeat('---|', count($roles)) . "\n";
    foreach ($grid as $route => $byRole) {
        $md .= "| $route | " . implode(' | ', array_map(fn($role) => $byRole[$role] ?? '', $roles)) . " |\n";
    }
    file_put_contents("$out/role_matrix.md", $md);
}

// routes.txt — straight from the router
try {
    $app = new Application(Config::fromEnvironment("$root/.env"), ['queue' => 'sync']);
    $lines = array_map(fn($r) => sprintf('%-6s %-62s %-7s %s', $r['method'], $r['path'], $r['auth'], $r['permission'] ?? '-'),
        $app->router->routeList());
    file_put_contents("$out/routes.txt", "# method path auth permission\n" . implode("\n", $lines) . "\n");
} catch (Throwable $e) {
    file_put_contents("$out/routes.txt", 'Could not boot the app: ' . $e->getMessage() . "\n");
}

echo $log, "\n", $code === 0 ? 'PHASE 5 GATE TESTS: ALL GREEN' : "PHASE 5 GATE TESTS: FAILED (exit $code)", "\nEvidence written to $out\n";
exit($code);
