<?php
declare(strict_types=1);

/**
 * Digital Adashe — database migration / seed / verify runner (Phase 1).
 *
 * Usage (from backend/):
 *   php bin/db.php migrate          Apply pending migrations (database/migrations/*.sql)
 *   php bin/db.php seed             Apply seeds (database/seeds/*.sql) — idempotent
 *   php bin/db.php verify           Run database/verify/verify_phase1.sql; exit 1 on any FAIL
 *   php bin/db.php status           List migrations: applied / pending / CHANGED
 *   php bin/db.php fresh --force    Drop every object in DB_DATABASE, then migrate + seed
 *                                   (refused unless APP_ENV is local or testing)
 *
 * Connection comes from environment variables, falling back to backend/.env:
 *   DB_HOST, DB_PORT, DB_DATABASE, DB_USERNAME, DB_PASSWORD
 * No credentials are stored in this file.
 *
 * Plain PHP 8.2 + pdo_mysql; no Composer dependency.
 */

const ROOT = __DIR__ . '/..';
const MIGRATIONS_DIR = ROOT . '/database/migrations';
const SEEDS_DIR = ROOT . '/database/seeds';
const VERIFY_FILE = ROOT . '/database/verify/verify_phase1.sql';

/** Routines capture sql_mode at CREATE time, so pin a strict mode for every session. */
const SQL_MODE = 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,'
    . 'ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION';

exit(main($argv));

function main(array $argv): int
{
    $command = $argv[1] ?? 'help';
    $force = in_array('--force', $argv, true);

    try {
        loadEnv(ROOT . '/.env');
        switch ($command) {
            case 'migrate':
                return migrate(connect());
            case 'seed':
                return seed(connect());
            case 'verify':
                return verify(connect());
            case 'status':
                return status(connect());
            case 'fresh':
                return fresh(connect(), $force);
            default:
                fwrite(STDOUT, "Usage: php bin/db.php migrate|seed|verify|status|fresh [--force]\n");
                return $command === 'help' ? 0 : 2;
        }
    } catch (Throwable $e) {
        fwrite(STDERR, "ERROR: " . $e->getMessage() . "\n");
        return 1;
    }
}

// ---------------------------------------------------------------------------
// Environment & connection
// ---------------------------------------------------------------------------

function loadEnv(string $path): void
{
    if (!is_file($path)) {
        return;
    }
    foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
            continue;
        }
        [$key, $value] = array_map('trim', explode('=', $line, 2));
        if (strlen($value) >= 2 && ($value[0] === '"' || $value[0] === "'") && $value[-1] === $value[0]) {
            $value = substr($value, 1, -1);
        }
        // Real environment variables win over .env
        if (getenv($key) === false) {
            putenv("$key=$value");
        }
    }
}

function env(string $key, ?string $default = null): ?string
{
    $v = getenv($key);
    return $v === false ? $default : $v;
}

function connect(): PDO
{
    $db = env('DB_DATABASE');
    if ($db === null || $db === '') {
        throw new RuntimeException('DB_DATABASE is not set (export it or set it in backend/.env)');
    }
    if (!preg_match('/^[A-Za-z0-9_]+$/', $db)) {
        throw new RuntimeException('DB_DATABASE may only contain letters, digits and underscores');
    }
    $dsn = sprintf(
        'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
        env('DB_HOST', '127.0.0.1'),
        env('DB_PORT', '3306'),
        $db
    );
    $pdo = new PDO($dsn, env('DB_USERNAME', 'root'), env('DB_PASSWORD', ''), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::MYSQL_ATTR_MULTI_STATEMENTS => false,
    ]);
    $pdo->exec("SET SESSION sql_mode = '" . SQL_MODE . "'");
    $pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci");

    $version = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
    if (version_compare(preg_replace('/[^0-9.].*$/', '', $version), '8.0.16', '<')) {
        throw new RuntimeException("MySQL 8.0.16+ required (CHECK constraints); server is $version");
    }
    return $pdo;
}

// ---------------------------------------------------------------------------
// Commands
// ---------------------------------------------------------------------------

function ensureMigrationsTable(PDO $pdo): void
{
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS schema_migration (
            Id        BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            Migration VARCHAR(190)    NOT NULL,
            Checksum  CHAR(64)        NOT NULL,
            AppliedAt DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
            PRIMARY KEY (Id),
            UNIQUE KEY uq_sm_migration (Migration)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
}

/** @return array<string,string> migration => checksum */
function appliedMigrations(PDO $pdo): array
{
    ensureMigrationsTable($pdo);
    $rows = $pdo->query('SELECT Migration, Checksum FROM schema_migration ORDER BY Migration')->fetchAll();
    return array_column($rows, 'Checksum', 'Migration');
}

/** @return list<string> */
function sqlFiles(string $dir): array
{
    $files = glob($dir . '/*.sql') ?: [];
    sort($files, SORT_STRING);
    return $files;
}

function migrate(PDO $pdo): int
{
    $applied = appliedMigrations($pdo);
    $count = 0;

    foreach (sqlFiles(MIGRATIONS_DIR) as $file) {
        $name = basename($file);
        $sum = hash_file('sha256', $file);

        if (isset($applied[$name])) {
            if (!hash_equals($applied[$name], $sum)) {
                throw new RuntimeException(
                    "Applied migration $name has been modified since it ran. "
                    . 'Migrations are forward-only: add a new migration instead.'
                );
            }
            continue;
        }

        fwrite(STDOUT, "  migrating  $name ... ");
        runSqlFile($pdo, $file);
        $stmt = $pdo->prepare('INSERT INTO schema_migration (Migration, Checksum) VALUES (?, ?)');
        $stmt->execute([$name, $sum]);
        fwrite(STDOUT, "done\n");
        $count++;
    }

    fwrite(STDOUT, $count === 0 ? "Nothing to migrate.\n" : "Applied $count migration(s).\n");
    return 0;
}

function seed(PDO $pdo): int
{
    foreach (sqlFiles(SEEDS_DIR) as $file) {
        fwrite(STDOUT, '  seeding    ' . basename($file) . ' ... ');
        runSqlFile($pdo, $file);
        fwrite(STDOUT, "done\n");
    }
    return 0;
}

function verify(PDO $pdo): int
{
    $rows = [];
    foreach (splitSql((string) file_get_contents(VERIFY_FILE)) as $sql) {
        $stmt = $pdo->query($sql);
        if ($stmt->columnCount() > 0) {          // skip SET … and other non-SELECT statements
            $rows = array_merge($rows, $stmt->fetchAll());
        }
    }

    $w = [12, 52, 14, 14];
    $line = fn(array $c) => sprintf(
        "%-{$w[0]}s %-{$w[1]}s %-{$w[2]}s %-{$w[3]}s %s\n",
        ...array_map(fn($v) => mb_strimwidth((string) $v, 0, 60, '…'), $c)
    );
    fwrite(STDOUT, $line(['Group', 'Check', 'Expected', 'Actual', 'Result']));
    fwrite(STDOUT, str_repeat('-', 102) . "\n");

    $fail = 0;
    foreach ($rows as $r) {
        fwrite(STDOUT, $line([$r['CheckGroup'], $r['CheckName'], $r['Expected'], $r['Actual'], $r['Result']]));
        if ($r['Result'] !== 'PASS') {
            $fail++;
        }
    }
    fwrite(STDOUT, str_repeat('-', 102) . "\n");
    fwrite(STDOUT, sprintf("%d checks, %d passed, %d failed  =>  %s\n",
        count($rows), count($rows) - $fail, $fail, $fail === 0 && $rows ? 'PHASE 1 VERIFY: PASS' : 'PHASE 1 VERIFY: FAIL'));

    return ($fail === 0 && $rows) ? 0 : 1;
}

function status(PDO $pdo): int
{
    $applied = appliedMigrations($pdo);
    foreach (sqlFiles(MIGRATIONS_DIR) as $file) {
        $name = basename($file);
        $state = !isset($applied[$name]) ? 'PENDING'
            : (hash_equals($applied[$name], hash_file('sha256', $file)) ? 'applied' : 'CHANGED');
        fwrite(STDOUT, sprintf("  %-8s %s\n", $state, $name));
    }
    return 0;
}

function fresh(PDO $pdo, bool $force): int
{
    $appEnv = env('APP_ENV', 'production');
    if (!in_array($appEnv, ['local', 'testing'], true)) {
        throw new RuntimeException("fresh is refused when APP_ENV=$appEnv (only local/testing).");
    }
    if (!$force) {
        throw new RuntimeException('fresh drops EVERY object in ' . env('DB_DATABASE') . '. Re-run with --force.');
    }

    $db = env('DB_DATABASE');
    fwrite(STDOUT, "Dropping all objects in `$db` ...\n");
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    try {
        $q = $pdo->prepare('SELECT TABLE_NAME, TABLE_TYPE FROM information_schema.TABLES WHERE TABLE_SCHEMA = ?');
        $q->execute([$db]);
        foreach ($q->fetchAll() as $t) {
            $kind = $t['TABLE_TYPE'] === 'VIEW' ? 'VIEW' : 'TABLE';
            $pdo->exec("DROP $kind IF EXISTS `" . str_replace('`', '``', $t['TABLE_NAME']) . '`');
        }
        $q = $pdo->prepare('SELECT ROUTINE_NAME, ROUTINE_TYPE FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = ?');
        $q->execute([$db]);
        foreach ($q->fetchAll() as $r) {
            $pdo->exec("DROP {$r['ROUTINE_TYPE']} IF EXISTS `" . str_replace('`', '``', $r['ROUTINE_NAME']) . '`');
        }
    } finally {
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    }

    migrate($pdo);
    return seed($pdo);
}

// ---------------------------------------------------------------------------
// SQL file execution (supports mysql-client style DELIMITER directives)
// ---------------------------------------------------------------------------

function runSqlFile(PDO $pdo, string $file): void
{
    foreach (splitSql((string) file_get_contents($file)) as $i => $sql) {
        try {
            $pdo->exec($sql);
        } catch (PDOException $e) {
            $preview = preg_replace('/\s+/', ' ', mb_substr($sql, 0, 160));
            throw new RuntimeException(basename($file) . " statement #" . ($i + 1) . " failed: "
                . $e->getMessage() . "\n  SQL: $preview");
        }
    }
}

/**
 * Split a SQL script into statements, honouring quotes, comments and
 * `DELIMITER xx` lines (as used by the mysql CLI for routine bodies).
 *
 * @return list<string>
 */
function splitSql(string $sql): array
{
    $sql = str_replace(["\r\n", "\r"], "\n", $sql);
    $statements = [];
    $buf = '';
    $delim = ';';
    $len = strlen($sql);
    $i = 0;
    $atLineStart = true;

    while ($i < $len) {
        // DELIMITER directive: only at the start of a line, outside any statement
        if ($atLineStart && trim($buf) === ''
            && preg_match('/\G[ \t]*DELIMITER[ \t]+(\S+)[ \t]*(?:\n|$)/Ai', $sql, $m, 0, $i)) {
            $delim = $m[1];
            $i += strlen($m[0]);
            $buf = '';
            continue;
        }

        $c = $sql[$i];
        $next = $sql[$i + 1] ?? '';

        // -- line comment (mysql requires whitespace after --) or # comment
        if (($c === '-' && $next === '-' && in_array($sql[$i + 2] ?? "\n", [' ', "\t", "\n"], true)) || $c === '#') {
            $end = strpos($sql, "\n", $i);
            $i = $end === false ? $len : $end;
            continue;
        }
        // /* block comment */
        if ($c === '/' && $next === '*') {
            $end = strpos($sql, '*/', $i + 2);
            $i = $end === false ? $len : $end + 2;
            continue;
        }
        // quoted string / identifier
        if ($c === "'" || $c === '"' || $c === '`') {
            $j = $i + 1;
            while ($j < $len) {
                if ($sql[$j] === '\\' && $c !== '`') { $j += 2; continue; }
                if ($sql[$j] === $c) {
                    if (($sql[$j + 1] ?? '') === $c) { $j += 2; continue; }   // doubled quote
                    break;
                }
                $j++;
            }
            $buf .= substr($sql, $i, $j - $i + 1);
            $i = $j + 1;
            $atLineStart = false;
            continue;
        }
        // delimiter
        if (substr_compare($sql, $delim, $i, strlen($delim)) === 0) {
            if (trim($buf) !== '') {
                $statements[] = trim($buf);
            }
            $buf = '';
            $i += strlen($delim);
            $atLineStart = false;
            continue;
        }

        $buf .= $c;
        $atLineStart = ($c === "\n");
        $i++;
    }
    if (trim($buf) !== '') {
        $statements[] = trim($buf);
    }
    return $statements;
}
