<?php
declare(strict_types=1);

namespace Adashe\Infrastructure\Database;

use Adashe\Infrastructure\Config\Config;
use PDO;

final class ConnectionFactory
{
    /** Same strict mode the migration runner pins (routines capture it at CREATE). */
    private const SQL_MODE = 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,'
        . 'ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION';

    public static function create(Config $config, string $prefix = 'DB_'): PDO
    {
        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            $config->string($prefix . 'HOST', '127.0.0.1'),
            $config->int($prefix . 'PORT', 3306),
            $config->string($prefix . 'DATABASE')
        );
        $pdo = new PDO($dsn, $config->string($prefix . 'USERNAME', 'root'), $config->optional($prefix . 'PASSWORD'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STRINGIFY_FETCHES => false,
            PDO::MYSQL_ATTR_MULTI_STATEMENTS => false,
        ]);
        $pdo->exec("SET SESSION sql_mode = '" . self::SQL_MODE . "'");
        // All timestamps are stored and compared in UTC.
        $pdo->exec("SET time_zone = '+00:00'");
        $pdo->exec('SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci');
        return $pdo;
    }
}
