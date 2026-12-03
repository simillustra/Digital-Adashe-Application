<?php
declare(strict_types=1);

/**
 * Phase 4 — Evidence Gate.
 *
 *   php bin/phase4-evidence.php        (or: composer evidence:phase4)
 *
 * Runs Phase4CriticalTest (T1–T5) against the *_test database from backend/.env,
 * then copies tests/REPORT.md and the PHPUnit log to ../evidence/phase4/.
 * Exit code = PHPUnit's exit code (0 only if T1–T5 are all green).
 */

$root = dirname(__DIR__);
$out = dirname($root) . '/evidence/phase4';
@mkdir($out, 0775, true);

$phpunit = $root . '/vendor/bin/phpunit';
$cmd = [PHP_BINARY, is_file($phpunit) ? $phpunit : $root . '/vendor/phpunit/phpunit/phpunit',
    '--colors=never', '--testdox', '--filter', 'Phase4CriticalTest'];

$proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $root);
$log = stream_get_contents($pipes[1]);
fclose($pipes[1]);
$code = proc_close($proc);

$header = '# Phase 4 PHPUnit log — ' . gmdate('Y-m-d\TH:i\Z') . ' — PHP ' . PHP_VERSION . ' — exit ' . $code . "\n\n";
file_put_contents("$out/phpunit_phase4.txt", $header . $log);
if (is_file("$root/tests/REPORT.md")) {
    copy("$root/tests/REPORT.md", "$out/REPORT.md");
}
echo $log, "\n", $code === 0 ? "PHASE 4 CRITICAL TESTS: ALL GREEN" : "PHASE 4 CRITICAL TESTS: FAILED (exit $code)",
    "\nEvidence written to $out\n";
exit($code);
