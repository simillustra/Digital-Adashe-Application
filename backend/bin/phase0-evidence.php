<?php
declare(strict_types=1);

/**
 * Phase 0 — Evidence Gate collector.
 *
 * Run from backend/ on the dev machine (Laragon terminal, PowerShell or bash):
 *
 *     php bin/phase0-evidence.php
 *
 * Writes evidence/phase0/*.txt at the repo root:
 *   01_tree.txt              monorepo tree (excludes .git, vendor, node_modules, docs binaries)
 *   02_composer_install.txt  php -v, composer --version, composer validate, composer install
 *   03_phpunit.txt           vendor/bin/phpunit --testsuite Unit
 *   04_secrets_check.txt     git check-ignore for .env / vendor, tracked .env files (must be none)
 *   00_summary.txt           PASS / FAIL per Phase 0 gate item
 *
 * Exit code 0 only if every gate item passes. Reads no secrets and prints no env values.
 */

const BACKEND = __DIR__ . '/..';
const REPO = __DIR__ . '/../..';

$out = REPO . '/evidence/phase0';
if (!is_dir($out) && !mkdir($out, 0775, true) && !is_dir($out)) {
    fwrite(STDERR, "Cannot create $out\n");
    exit(1);
}
chdir(BACKEND);

$php = escapeshellarg(PHP_BINARY);
$results = [];
$stamp = '# ' . gmdate('Y-m-d\TH:i\Z') . ' · ' . php_uname('s') . ' ' . php_uname('r') . ' · PHP ' . PHP_VERSION . "\n\n";

// 01 — tree ------------------------------------------------------------------
$tree = $stamp . "digital-adashe.io/\n" . tree(realpath(REPO), '', 0, 3);
file_put_contents("$out/01_tree.txt", $tree);
$dirsOk = true;
foreach (['backend', 'docs', 'admin-web', 'member-web', 'mobile'] as $d) {
    $dirsOk = $dirsOk && is_dir(REPO . "/$d");
}
foreach (['Domain', 'Application', 'Infrastructure', 'Http', 'Notifications'] as $d) {
    $dirsOk = $dirsOk && is_dir(BACKEND . "/src/$d");
}
$dirsOk = $dirsOk && is_dir(BACKEND . '/tests/Unit') && is_dir(BACKEND . '/tests/Integration');
$results['Monorepo + backend/src + tests folders exist'] = $dirsOk;

// 02 — composer --------------------------------------------------------------
$log = $stamp;
[$c, $o] = run("$php -v");                                   $log .= "\$ php -v\n$o\n";
[$c, $o] = run('composer --version');                         $log .= "\$ composer --version\n$o\n";
$results['Composer available'] = $c === 0;
[$c, $o] = run('composer validate --no-check-publish');       $log .= "\$ composer validate --no-check-publish\nexit $c\n$o\n";
$results['composer.json valid'] = $c === 0;
[$c, $o] = run('composer install --no-interaction --no-progress');
$log .= "\$ composer install --no-interaction --no-progress\nexit $c\n$o\n";
$results['composer install succeeds'] = $c === 0 && is_file(BACKEND . '/vendor/autoload.php');
file_put_contents("$out/02_composer_install.txt", $log);

// 03 — phpunit ---------------------------------------------------------------
$log = $stamp;
if (is_file(BACKEND . '/vendor/bin/phpunit')) {
    [$c, $o] = run("$php vendor/bin/phpunit --version");      $log .= "\$ vendor/bin/phpunit --version\n$o\n";
    [$c, $o] = run("$php vendor/bin/phpunit --testsuite Unit --testdox");
    $log .= "\$ vendor/bin/phpunit --testsuite Unit --testdox\nexit $c\n$o\n";
    $results['PHPUnit runs (Unit suite green)'] = $c === 0;
} else {
    $log .= "vendor/bin/phpunit not found — composer install did not complete.\n";
    $results['PHPUnit runs (Unit suite green)'] = false;
}
file_put_contents("$out/03_phpunit.txt", $log);

// 04 — secrets ---------------------------------------------------------------
$log = $stamp;
chdir(REPO);
[$c, $o] = run('git check-ignore -v backend/.env backend/vendor/autoload.php');
$log .= "\$ git check-ignore -v backend/.env backend/vendor/autoload.php\nexit $c\n$o\n";
$ignored = $c === 0 && substr_count(trim($o), "\n") >= 1;
[$c2, $o2] = run('git ls-files -- "*.env" ".env" "**/.env" "*.pem" "*.key" "credentials.json"');
$log .= "\$ git ls-files (tracked .env / key files — must be empty)\n" . ($o2 === '' ? "(none)\n" : $o2) . "\n";
$results['.env and vendor/ are git-ignored'] = $ignored;
$results['No secret files tracked by git'] = $c2 === 0 && trim($o2) === '';
file_put_contents("$out/04_secrets_check.txt", $log);

// 00 — summary ---------------------------------------------------------------
$pass = !in_array(false, $results, true);
$sum = $stamp;
foreach ($results as $item => $ok) {
    $sum .= sprintf("[%s] %s\n", $ok ? 'PASS' : 'FAIL', $item);
}
$sum .= "\nPHASE 0 EVIDENCE: " . ($pass ? 'PASS' : 'FAIL') . "\n";
file_put_contents("$out/00_summary.txt", $sum);
fwrite(STDOUT, $sum . "Evidence written to evidence/phase0/\n");
exit($pass ? 0 : 1);

// ---------------------------------------------------------------------------

/** @return array{0:int,1:string} exit code, combined stdout+stderr */
function run(string $cmd): array
{
    $proc = proc_open($cmd . ' 2>&1', [1 => ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) {
        return [127, "could not start: $cmd\n"];
    }
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    return [proc_close($proc), (string) $output];
}

function tree(string $dir, string $prefix, int $depth, int $max): string
{
    $skip = ['.git', 'vendor', 'node_modules', '.phpunit.cache', '.idea', '.vscode'];
    $items = array_values(array_filter(scandir($dir) ?: [], fn($n) => $n !== '.' && $n !== '..' && !in_array($n, $skip, true)));
    usort($items, fn($a, $b) => [!is_dir("$dir/$a"), $a] <=> [!is_dir("$dir/$b"), $b]);
    $s = '';
    foreach ($items as $i => $name) {
        $last = $i === count($items) - 1;
        $path = "$dir/$name";
        $s .= $prefix . ($last ? '└── ' : '├── ') . $name . (is_dir($path) ? '/' : '') . "\n";
        if (is_dir($path) && $depth + 1 < $max) {
            $s .= tree($path, $prefix . ($last ? '    ' : '│   '), $depth + 1, $max);
        }
    }
    return $s;
}
