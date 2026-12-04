<?php
declare(strict_types=1);

/**
 * Sign everyone out (RUNBOOK.md → Rotate JWT secret / incident response). Audited (ALL_SESSIONS_REVOKED).
 *
 *   php bin/revoke-sessions.php --scope=all|members|staff --reason="JWT secret rotated after suspected leak" --yes
 */

use Adashe\Infrastructure\Config\Config;
use Adashe\Infrastructure\Database\ConnectionFactory;
use Adashe\Infrastructure\Persistence\AuditLogger;
use Adashe\Infrastructure\Persistence\SessionRevoker;

require dirname(__DIR__) . '/vendor/autoload.php';

$opts = getopt('', ['scope:', 'reason:', 'yes']);
$scope = (string) ($opts['scope'] ?? '');
$reason = (string) ($opts['reason'] ?? '');
if (!isset($opts['yes']) || !in_array($scope, ['all', 'members', 'staff'], true) || mb_strlen(trim($reason)) < 5) {
    fwrite(STDERR, "Usage: php bin/revoke-sessions.php --scope=all|members|staff --reason=\"why (≥ 5 chars)\" --yes\n"
        . "Every matching session is revoked immediately: people must sign in again.\n");
    exit(2);
}
$pdo = ConnectionFactory::create(Config::fromEnvironment(dirname(__DIR__) . '/.env'));
$n = (new SessionRevoker($pdo, new AuditLogger($pdo)))->revokeAll($scope, $reason, \Adashe\Infrastructure\Clock\DbTime::format(new DateTimeImmutable('now', new DateTimeZone('UTC'))));
printf("Revoked %d member session(s) and %d staff session(s). Audited as ALL_SESSIONS_REVOKED.\n", $n['members'], $n['staff']);
