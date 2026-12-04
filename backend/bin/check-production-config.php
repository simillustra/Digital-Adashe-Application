<?php
declare(strict_types=1);

/**
 * Production configuration check (RUNBOOK.md → Deploy, step 2). Reads the real environment plus backend/.env
 * (environment wins), prints PASS / WARN / FAIL per rule and exits 1 when anything FAILs. Never prints values.
 *
 *   php bin/check-production-config.php            # on the production server, before switching traffic
 */

use Adashe\Infrastructure\Config\ProductionConfigCheck;

require dirname(__DIR__) . '/vendor/autoload.php';

$env = [];
$file = dirname(__DIR__) . '/.env';
if (is_file($file)) {
    foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
            continue;
        }
        [$k, $v] = array_map('trim', explode('=', $line, 2));
        if (strlen($v) >= 2 && ($v[0] === '"' || $v[0] === "'") && $v[-1] === $v[0]) {
            $v = substr($v, 1, -1);
        }
        $env[$k] = $v;
    }
}
foreach (getenv() as $k => $v) {
    $env[(string) $k] = (string) $v;
}

$findings = ProductionConfigCheck::run($env);
foreach ($findings as $f) {
    printf("%-4s  %-34s %s\n", $f['level'], $f['key'], $f['level'] === 'PASS' ? '' : $f['message']);
}
$fails = count(array_filter($findings, fn($f) => $f['level'] === 'FAIL'));
$warns = count(array_filter($findings, fn($f) => $f['level'] === 'WARN'));
printf("\n%d FAIL, %d WARN, %d PASS\n", $fails, $warns, count($findings) - $fails - $warns);
exit($fails > 0 ? 1 : 0);
