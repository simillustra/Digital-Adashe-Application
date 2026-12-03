<?php
declare(strict_types=1);

/**
 * Create a staff account (admin_user). No admin-invite flow exists yet (Phase 5).
 *
 *   php bin/admin-create.php --email=treasurer@example.org --name="Ada Treasurer" --role=TREASURER
 *
 * The password is NEVER taken from argv (shell history / process list):
 * it is read from ADMIN_PASSWORD in the environment, or prompted on STDIN.
 * Minimum 12 characters. Audited as ADMIN_USER_CREATED (SYSTEM).
 */

use Adashe\Application\Admin\AdminContext;
use Adashe\Infrastructure\Config\Config;
use Adashe\Infrastructure\Database\ConnectionFactory;
use Adashe\Infrastructure\Persistence\AuditLogger;
use Adashe\Infrastructure\Security\PasswordHasher;
use Adashe\Infrastructure\Security\Random;

require dirname(__DIR__) . '/vendor/autoload.php';

$opt = getopt('', ['email:', 'name:', 'role:']);
$email = strtolower(trim((string) ($opt['email'] ?? '')));
$name = trim((string) ($opt['name'] ?? ''));
$role = strtoupper(trim((string) ($opt['role'] ?? '')));
if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $name === '' || !in_array($role, AdminContext::ROLES, true)) {
    fwrite(STDERR, "Usage: php bin/admin-create.php --email=EMAIL --name=\"FULL NAME\" --role=" . implode('|', AdminContext::ROLES) . "\n");
    exit(2);
}

$password = getenv('ADMIN_PASSWORD');
if ($password === false || $password === '') {
    fwrite(STDOUT, 'Password (min 12 chars, input visible on Windows): ');
    $password = rtrim((string) fgets(STDIN), "\r\n");
}
if (strlen($password) < 12) {
    fwrite(STDERR, "Password must be at least 12 characters.\n");
    exit(2);
}

$config = Config::fromEnvironment(dirname(__DIR__) . '/.env');
$pdo = ConnectionFactory::create($config);
$hasher = new PasswordHasher($config->int('ARGON2_MEMORY_COST', 65536), $config->int('ARGON2_TIME_COST', 4), $config->int('ARGON2_THREADS', 1));

$exists = $pdo->prepare('SELECT 1 FROM admin_user WHERE Email = ?');
$exists->execute([$email]);
if ($exists->fetchColumn()) {
    fwrite(STDERR, "An admin with that email already exists.\n");
    exit(1);
}
$uuid = Random::uuid();
$pdo->prepare('INSERT INTO admin_user (Uuid, FullName, Email, PasswordHash, Role, IsActive) VALUES (?, ?, ?, ?, ?, 1)')
    ->execute([$uuid, $name, $email, $hasher->hash($password), $role]);
$id = (int) $pdo->lastInsertId();
(new AuditLogger($pdo))->log('SYSTEM', null, 'ADMIN_USER_CREATED', 'admin_user', $id, null,
    ['Email' => $email, 'Role' => $role, 'Via' => 'bin/admin-create.php'], null, 'cli');
echo "Created $role $email (Uuid $uuid)\n";
