<?php
declare(strict_types=1);

namespace Adashe\Application\Admin;

use Adashe\Http\Exception\ApiException;
use Adashe\Infrastructure\Clock\DbTime;
use Adashe\Infrastructure\Persistence\AuditLogger;
use Adashe\Infrastructure\Security\PasswordHasher;
use Adashe\Infrastructure\Security\Random;
use PDO;
use Psr\Clock\ClockInterface;

/**
 * Admin Web PRD §2.3 / §10 — staff users and role assignment (SUPER_ADMIN only).
 *
 *  invite          { FullName, Email, Phone?, Role } → account with a one-time TemporaryPassword
 *                  (returned once, never stored or logged in clear) and MustChangePassword = 1
 *  update          { Role?, IsActive?, FullName?, Phone? } — deactivation/role change takes effect at once
 *                  (every request re-reads admin_user); deactivation revokes all the staff member's sessions
 *  reset-password  → new TemporaryPassword, MustChangePassword = 1, sessions revoked
 *
 * Guard: the last active SUPER_ADMIN can never be deactivated or given another role (PRD §10.1).
 */
final class StaffService
{
    use Transactional;

    public function __construct(
        private readonly PDO $pdo,
        private readonly PasswordHasher $hasher,
        private readonly AuditLogger $audit,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * GET /admin/staff-users — Query: role, is_active, search, page, per_page
     * @param array<string,mixed> $query
     * @return array{data:list<array<string,mixed>>,meta:array<string,int>}
     */
    public function list(array $query): array
    {
        $q = new ListQuery($query);
        [$page, $per] = $q->page();
        $role = $q->enum('role', AdminContext::ROLES);
        $active = $q->bool('is_active');
        $search = $q->string('search', 100);
        $q->check();
        $where = ['1=1'];
        $args = [];
        if ($role !== null) {
            $where[] = 'Role = ?';
            $args[] = $role;
        }
        if ($active !== null) {
            $where[] = 'IsActive = ?';
            $args[] = $active ? 1 : 0;
        }
        if ($search !== null) {
            $where[] = '(FullName LIKE ? OR Email LIKE ?)';
            array_push($args, ListQuery::like($search), ListQuery::like($search));
        }
        $w = implode(' AND ', $where);
        $c = $this->pdo->prepare("SELECT COUNT(*) FROM admin_user WHERE $w");
        $c->execute($args);
        $st = $this->pdo->prepare("SELECT * FROM admin_user WHERE $w ORDER BY FullName, Id LIMIT $per OFFSET " . (($page - 1) * $per));
        $st->execute($args);
        return ['data' => array_map([self::class, 'view'], $st->fetchAll()), 'meta' => ListQuery::meta($page, $per, (int) $c->fetchColumn())];
    }

    /** GET /admin/staff-users/{uuid} @return array<string,mixed> */
    public function detail(string $uuid): array
    {
        return self::view($this->find($uuid)) + ['Permissions' => Permissions::forRole((string) $this->find($uuid)['Role'])];
    }

    /**
     * POST /admin/staff-users
     * @param array<string,mixed> $in
     * @return array<string,mixed>
     */
    public function invite(AdminContext $admin, array $in, ?string $ip, ?string $ua): array
    {
        $b = new BodyInput($in);
        $name = $b->string('FullName', true, 150, 2);
        $email = $b->email('Email', true);
        $phone = $b->string('Phone', false, 20);
        $role = $b->enum('Role', true, AdminContext::ROLES);
        $b->check();

        $temp = self::temporaryPassword();
        $row = $this->transaction(function () use ($admin, $name, $email, $phone, $role, $temp, $ip, $ua): array {
            $dup = $this->pdo->prepare('SELECT 1 FROM admin_user WHERE Email = ?');
            $dup->execute([$email]);
            if ($dup->fetchColumn()) {
                throw ApiException::conflict(['Email' => ['A staff account with this email already exists.']]);
            }
            $uuid = Random::uuid();
            $this->pdo->prepare('INSERT INTO admin_user (Uuid, FullName, Email, Phone, PasswordHash, Role, IsActive, MustChangePassword)
                                 VALUES (?, ?, ?, ?, ?, ?, 1, 1)')
                ->execute([$uuid, $name, $email, $phone, $this->hasher->hash($temp), $role]);
            $id = (int) $this->pdo->lastInsertId();
            $this->audit->log('ADMIN', $admin->adminUserId, 'STAFF_INVITED', 'admin_user', $id, null,
                ['Email' => $email, 'Role' => $role, 'FullName' => $name], $ip, $ua);
            return $this->find($uuid);
        });
        return self::view($row) + ['TemporaryPassword' => $temp];
    }

    /**
     * PATCH /admin/staff-users/{uuid}
     * @param array<string,mixed> $in
     * @return array<string,mixed>
     */
    public function update(AdminContext $admin, string $uuid, array $in, ?string $ip, ?string $ua): array
    {
        $b = new BodyInput($in);
        $role = $b->enum('Role', false, AdminContext::ROLES);
        $active = $b->bool('IsActive', false);
        $name = $b->string('FullName', false, 150, 2);
        $phone = $b->string('Phone', false, 20);
        if ($role === null && $active === null && $name === null && $phone === null) {
            $b->error('Role', 'Provide at least one of Role, IsActive, FullName, Phone.');
        }
        $b->check();

        return self::view($this->transaction(function () use ($admin, $uuid, $role, $active, $name, $phone, $ip, $ua): array {
            $u = $this->find($uuid, true);
            $wasActiveSuper = $u['Role'] === 'SUPER_ADMIN' && (int) $u['IsActive'] === 1;
            $staysActiveSuper = ($role ?? $u['Role']) === 'SUPER_ADMIN' && ($active ?? ((int) $u['IsActive'] === 1));
            if ($wasActiveSuper && !$staysActiveSuper && $this->activeSuperAdmins() <= 1) {
                throw BodyInput::rule('The last active SUPER_ADMIN cannot be deactivated or given another role.', $role !== null ? 'Role' : 'IsActive');
            }
            $old = [];
            $new = [];
            $set = [];
            $args = [];
            foreach (['Role' => $role, 'FullName' => $name, 'Phone' => $phone] as $col => $v) {
                if ($v !== null && $v !== $u[$col]) {
                    [$old[$col], $new[$col], $set[], $args[]] = [$u[$col], $v, "$col = ?", $v];
                }
            }
            if ($active !== null && $active !== ((int) $u['IsActive'] === 1)) {
                [$old['IsActive'], $new['IsActive'], $set[], $args[]] = [(int) $u['IsActive'] === 1, $active, 'IsActive = ?', $active ? 1 : 0];
            }
            if ($set !== []) {
                $args[] = $u['Id'];
                $this->pdo->prepare('UPDATE admin_user SET ' . implode(', ', $set) . ' WHERE Id = ?')->execute($args);
                $revoked = $active === false ? $this->revokeSessions((int) $u['Id'], 'DEACTIVATED') : 0;
                $action = isset($new['Role']) ? 'STAFF_ROLE_CHANGED' : (isset($new['IsActive']) ? ($active ? 'STAFF_ACTIVATED' : 'STAFF_DEACTIVATED') : 'STAFF_UPDATED');
                $this->audit->log('ADMIN', $admin->adminUserId, $action, 'admin_user', (int) $u['Id'], $old, $new + ['SessionsRevoked' => $revoked], $ip, $ua);
            }
            return $this->find($uuid);
        }));
    }

    /** POST /admin/staff-users/{uuid}/reset-password @return array<string,mixed> */
    public function resetPassword(AdminContext $admin, string $uuid, ?string $ip, ?string $ua): array
    {
        $temp = self::temporaryPassword();
        $row = $this->transaction(function () use ($admin, $uuid, $temp, $ip, $ua): array {
            $u = $this->find($uuid, true);
            $this->pdo->prepare('UPDATE admin_user SET PasswordHash = ?, MustChangePassword = 1 WHERE Id = ?')
                ->execute([$this->hasher->hash($temp), $u['Id']]);
            $revoked = $this->revokeSessions((int) $u['Id'], 'PASSWORD_RESET');
            $this->audit->log('ADMIN', $admin->adminUserId, 'STAFF_PASSWORD_RESET', 'admin_user', (int) $u['Id'], null,
                ['MustChangePassword' => true, 'SessionsRevoked' => $revoked], $ip, $ua);
            return $this->find($uuid);
        });
        return self::view($row) + ['TemporaryPassword' => $temp];
    }

    // ---------------------------------------------------------------- helpers

    /** @param array<string,mixed> $u @return array<string,mixed> */
    public static function view(array $u): array
    {
        return ['Uuid' => $u['Uuid'], 'FullName' => $u['FullName'], 'Email' => $u['Email'], 'Phone' => $u['Phone'],
            'Role' => $u['Role'], 'IsActive' => (bool) $u['IsActive'], 'MustChangePassword' => (bool) $u['MustChangePassword'],
            'LastLoginAt' => DbTime::iso($u['LastLoginAt']), 'CreatedAt' => DbTime::iso($u['CreatedAt'])];
    }

    /** @return array<string,mixed> */
    private function find(string $uuid, bool $lock = false): array
    {
        $q = $this->pdo->prepare('SELECT * FROM admin_user WHERE Uuid = ?' . ($lock ? ' FOR UPDATE' : ''));
        $q->execute([strtolower($uuid)]);
        return $q->fetch() ?: throw ApiException::notFound('Staff user not found.');
    }

    private function activeSuperAdmins(): int
    {
        // FOR UPDATE: two concurrent demotions cannot both see "2 left".
        return count($this->pdo->query("SELECT Id FROM admin_user WHERE Role = 'SUPER_ADMIN' AND IsActive = 1 FOR UPDATE")->fetchAll());
    }

    private function revokeSessions(int $adminUserId, string $reason): int
    {
        $st = $this->pdo->prepare('UPDATE admin_session SET RevokedAt = ?, RevokedReason = ? WHERE AdminUserId = ? AND RevokedAt IS NULL');
        $st->execute([$this->now(), $reason, $adminUserId]);
        return $st->rowCount();
    }

    /** 16 characters from an unambiguous alphabet + guaranteed digit and symbol (≥ 12-char staff minimum). */
    public static function temporaryPassword(): string
    {
        $alphabet = 'ABCDEFGHJKMNPQRSTUVWXYZabcdefghjkmnpqrstuvwxyz23456789';
        $p = '';
        for ($i = 0; $i < 14; $i++) {
            $p .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        return $p . random_int(2, 9) . '!#%*+-='[random_int(0, 6)];
    }
}
