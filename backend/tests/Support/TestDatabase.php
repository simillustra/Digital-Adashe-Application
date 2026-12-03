<?php
declare(strict_types=1);

namespace Adashe\Tests\Support;

use PDO;
use RuntimeException;
use Throwable;

/**
 * Makes `composer test` self-contained: before the first DB test, the *_test
 * database is created if missing and rebuilt from database/migrations +
 * database/seeds (`php bin/db.php fresh --force`), so the schema always
 * matches the files on disk.
 *
 * Safety: only ever touches a database whose name ends in "_test".
 * Opt out (use the DB as-is): DB_TEST_SKIP_PROVISION=1
 *
 * The DB_TEST_USERNAME account needs CREATE + SUPER (or
 * log_bin_trust_function_creators=1) because migrations create functions and
 * triggers. Laragon's root account has both.
 */
final class TestDatabase
{
    private static bool $provisioned = false;

    /** Holds a server-wide MySQL lock for the whole test process (see ensureProvisioned). */
    private static ?PDO $guard = null;

    public static function name(): string
    {
        $db = getenv('DB_TEST_DATABASE') ?: '';
        if ($db === '') {
            throw new RuntimeException('DB_TEST_DATABASE is not set. Set DB_TEST_* in backend/.env (see .env.example).');
        }
        if (!preg_match('/^[A-Za-z0-9_]+_test$/', $db)) {
            throw new RuntimeException("Refusing to use DB_TEST_DATABASE=$db: the name must end in _test.");
        }
        return $db;
    }

    public static function ensureProvisioned(): void
    {
        if (self::$provisioned) {
            return;
        }
        $db = self::name();
        if (getenv('DB_TEST_SKIP_PROVISION') === '1') {
            self::$provisioned = true;
            return;
        }

        $host = getenv('DB_TEST_HOST') ?: '127.0.0.1';
        $port = getenv('DB_TEST_PORT') ?: '3306';
        $user = getenv('DB_TEST_USERNAME') ?: 'root';
        $pass = getenv('DB_TEST_PASSWORD') ?: '';

        try {
            $server = new PDO("mysql:host=$host;port=$port;charset=utf8mb4", $user, $pass,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $server->exec("CREATE DATABASE IF NOT EXISTS `$db` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        } catch (Throwable $e) {
            throw new RuntimeException("Cannot reach MySQL at $host:$port as '$user' to prepare $db: " . $e->getMessage()
                . "\nIs MySQL running (Laragon: Start All)? Are DB_TEST_* in backend/.env correct?", 0, $e);
        }

        // One test run per test database at a time. A second run (e.g. `composer evidence:phase4` started while
        // `composer test` is still running) would `fresh` the DB under the first one and make it fail at random.
        // The lock lives as long as this PHP process keeps $server open.
        $got = (int) $server->query('SELECT GET_LOCK(' . $server->quote("adashe.tests.$db") . ', 0)')->fetchColumn();
        if ($got !== 1) {
            throw new RuntimeException("Another test run is already using $db. Wait for it to finish "
                . '(or use a different DB_TEST_DATABASE) and run the tests again.');
        }
        self::$guard = $server;

        // Run the real migration runner against the test DB (array command: no shell quoting issues on Windows).
        $env = array_merge(getenv(), [
            'APP_ENV' => 'testing',
            'DB_HOST' => $host,
            'DB_PORT' => $port,
            'DB_DATABASE' => $db,
            'DB_USERNAME' => $user,
            'DB_PASSWORD' => $pass,
        ]);
        $cmd = [PHP_BINARY, dirname(__DIR__, 2) . '/bin/db.php', 'fresh', '--force'];
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 2), $env);
        if (!is_resource($proc)) {
            throw new RuntimeException('Could not start bin/db.php to provision the test database.');
        }
        $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);

        if ($code !== 0) {
            $hint = str_contains($out, '1419') || str_contains($out, 'SUPER')
                ? "\nHint: '$user' needs the SUPER privilege (or set log_bin_trust_function_creators=1) to create functions/triggers. Use Laragon's root for DB_TEST_USERNAME."
                : '';
            throw new RuntimeException("Provisioning $db failed (bin/db.php fresh --force, exit $code):\n" . trim($out) . $hint);
        }
        self::$provisioned = true;
    }
}
