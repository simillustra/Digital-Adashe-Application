<?php
declare(strict_types=1);

namespace Adashe\Application\Admin;

use Adashe\Http\Exception\ApiException;
use Adashe\Infrastructure\Clock\DbTime;
use Adashe\Infrastructure\Persistence\AuditLogger;
use Adashe\Notifications\NotificationMessage;
use Adashe\Notifications\Notifier;
use PDO;
use Psr\Clock\ClockInterface;

/**
 * Detailed Endpoints PRD §8 / Admin Web PRD §9 — security incidents (basic): list, create, assign, update status, resolve.
 * Status: OPEN → INVESTIGATING → RESOLVED → CLOSED (OPEN/INVESTIGATING may go straight to RESOLVED or CLOSED;
 * RESOLVED may be re-opened to INVESTIGATING; CLOSED is final). ResolvedAt is set on RESOLVED/CLOSED.
 * A CRITICAL incident sends security.alert to SECURITY_ALERT_EMAILS ("Optional notification to configured
 * security contacts"; API-First PRD §2.6 "Critical security incident (admin only)").
 */
final class SecurityIncidentService
{
    use Transactional;

    public const CATEGORIES = ['PHYSICAL', 'CYBER', 'FRAUD', 'DRUG', 'OTHER'];
    public const SEVERITIES = ['LOW', 'MEDIUM', 'HIGH', 'CRITICAL'];
    public const STATUSES = ['OPEN', 'INVESTIGATING', 'RESOLVED', 'CLOSED'];
    private const TRANSITIONS = [
        'OPEN' => ['INVESTIGATING', 'RESOLVED', 'CLOSED'],
        'INVESTIGATING' => ['RESOLVED', 'CLOSED'],
        'RESOLVED' => ['INVESTIGATING', 'CLOSED'],
        'CLOSED' => [],
    ];

    /** @param list<string> $alertRecipients */
    public function __construct(
        private readonly PDO $pdo,
        private readonly AuditLogger $audit,
        private readonly Notifier $notifier,
        private readonly ClockInterface $clock,
        private readonly array $alertRecipients = [],
    ) {
    }

    /**
     * GET /admin/security-incidents — Query: status, severity, category, page, per_page
     * @param array<string,mixed> $query
     * @return array{data:list<array<string,mixed>>,meta:array<string,int>}
     */
    public function list(array $query): array
    {
        $q = new ListQuery($query);
        [$page, $per] = $q->page();
        $filters = [
            's.Status = ?' => $q->enum('status', self::STATUSES),
            's.Severity = ?' => $q->enum('severity', self::SEVERITIES),
            's.Category = ?' => $q->enum('category', self::CATEGORIES),
        ];
        $q->check();
        $where = ['1=1'];
        $args = [];
        foreach ($filters as $sql => $v) {
            if ($v !== null) {
                $where[] = $sql;
                $args[] = $v;
            }
        }
        $w = implode(' AND ', $where);
        $c = $this->pdo->prepare("SELECT COUNT(*) FROM security_incident s WHERE $w");
        $c->execute($args);
        $st = $this->pdo->prepare($this->sql() . " WHERE $w ORDER BY s.Id DESC LIMIT $per OFFSET " . (($page - 1) * $per));
        $st->execute($args);
        return ['data' => array_map([$this, 'view'], $st->fetchAll()), 'meta' => ListQuery::meta($page, $per, (int) $c->fetchColumn())];
    }

    /**
     * POST /admin/security-incidents — { Title, Category, Severity, Description, AssignedTo? }
     * @param array<string,mixed> $in
     * @return array<string,mixed>
     */
    public function create(AdminContext $admin, array $in, ?string $ip, ?string $ua): array
    {
        $b = new BodyInput($in);
        $title = $b->string('Title', true, 200, 3);
        $cat = $b->enum('Category', true, self::CATEGORIES);
        $sev = $b->enum('Severity', false, self::SEVERITIES) ?? 'MEDIUM';
        $desc = $b->string('Description', true, 5000, 3);
        $assigned = $b->string('AssignedTo', false, 100);
        $b->check();

        $row = $this->transaction(function () use ($admin, $title, $cat, $sev, $desc, $assigned, $ip, $ua): array {
            $this->pdo->prepare("INSERT INTO security_incident (Uuid, Title, Category, Severity, Description, Status, ReportedBy, AssignedTo, CreatedAt)
                                 VALUES (UUID(), ?, ?, ?, ?, 'OPEN', ?, ?, ?)")
                ->execute([$title, $cat, $sev, $desc, $admin->adminUserId, $assigned, $this->now()]);
            $id = (int) $this->pdo->lastInsertId();
            $this->audit->log('ADMIN', $admin->adminUserId, 'SECURITY_INCIDENT_CREATED', 'security_incident', $id, null,
                ['Title' => $title, 'Category' => $cat, 'Severity' => $sev, 'AssignedTo' => $assigned], $ip, $ua);
            return $this->find($id);
        });

        if ($sev === 'CRITICAL' && $this->alertRecipients !== []) {
            foreach ($this->alertRecipients as $to) {
                $this->notifier->queueToStaff(new NotificationMessage(
                    channel: 'email', to: $to, templateKey: 'security.alert',
                    templateData: ['Title' => $title, 'Category' => $cat, 'Severity' => $sev, 'Description' => $desc,
                        'ReportedBy' => $row['ReportedByName'], 'IncidentUuid' => $row['Uuid'], 'Subject' => 'CRITICAL security incident: ' . $title],
                    subject: 'CRITICAL security incident: ' . $title, priority: 'high', meta: ['security_incident_id' => (int) $row['Id']],
                ));
            }
            $this->audit->log('SYSTEM', null, 'SECURITY_ALERT_QUEUED', 'security_incident', (int) $row['Id'], null,
                ['Recipients' => count($this->alertRecipients)], $ip, $ua);
        }
        return $this->view($row);
    }

    /**
     * PATCH /admin/security-incidents/{uuid} — any of { Status, Severity, AssignedTo, Description }
     * @param array<string,mixed> $in
     * @return array<string,mixed>
     */
    public function update(AdminContext $admin, string $uuid, array $in, ?string $ip, ?string $ua): array
    {
        $b = new BodyInput($in);
        $status = $b->enum('Status', false, self::STATUSES);
        $sev = $b->enum('Severity', false, self::SEVERITIES);
        $assigned = $b->string('AssignedTo', false, 100);
        $desc = $b->string('Description', false, 5000, 3);
        if ($status === null && $sev === null && $assigned === null && $desc === null) {
            $b->error('Status', 'Provide at least one of Status, Severity, AssignedTo, Description.');
        }
        $b->check();

        return $this->view($this->transaction(function () use ($admin, $uuid, $status, $sev, $assigned, $desc, $ip, $ua): array {
            $q = $this->pdo->prepare('SELECT * FROM security_incident WHERE Uuid = ? FOR UPDATE');
            $q->execute([strtolower($uuid)]);
            $s = $q->fetch() ?: throw ApiException::notFound('Security incident not found.');
            if ($s['Status'] === 'CLOSED') {
                throw BodyInput::rule('A CLOSED incident cannot be changed.');
            }
            if ($status !== null && $status !== $s['Status'] && !in_array($status, self::TRANSITIONS[$s['Status']], true)) {
                throw BodyInput::rule("An incident cannot move from {$s['Status']} to $status.");
            }
            $set = [];
            $args = [];
            $old = [];
            $new = [];
            foreach (['Status' => $status, 'Severity' => $sev, 'AssignedTo' => $assigned, 'Description' => $desc] as $col => $v) {
                if ($v !== null && $v !== $s[$col]) {
                    $set[] = "$col = ?";
                    $args[] = $v;
                    $old[$col] = $col === 'Description' ? '(changed)' : $s[$col];
                    $new[$col] = $col === 'Description' ? '(changed)' : $v;
                }
            }
            if ($status !== null && in_array($status, ['RESOLVED', 'CLOSED'], true) && $s['ResolvedAt'] === null) {
                $set[] = 'ResolvedAt = ?';
                $args[] = $this->now();
            } elseif ($status === 'INVESTIGATING') {
                $set[] = 'ResolvedAt = NULL';
            }
            if ($set !== []) {
                $args[] = $s['Id'];
                $this->pdo->prepare('UPDATE security_incident SET ' . implode(', ', $set) . ' WHERE Id = ?')->execute($args);
                $this->audit->log('ADMIN', $admin->adminUserId, 'SECURITY_INCIDENT_UPDATED', 'security_incident', (int) $s['Id'], $old, $new, $ip, $ua);
            }
            return $this->find((int) $s['Id']);
        }));
    }

    // ---------------------------------------------------------------- helpers

    private function sql(): string
    {
        return 'SELECT s.*, a.FullName AS ReportedByName FROM security_incident s LEFT JOIN admin_user a ON a.Id = s.ReportedBy';
    }

    /** @return array<string,mixed> */
    private function find(int $id): array
    {
        $q = $this->pdo->prepare($this->sql() . ' WHERE s.Id = ?');
        $q->execute([$id]);
        return $q->fetch();
    }

    /** @param array<string,mixed> $s @return array<string,mixed> */
    private function view(array $s): array
    {
        return ['Uuid' => $s['Uuid'], 'Title' => $s['Title'], 'Category' => $s['Category'], 'Severity' => $s['Severity'],
            'Description' => $s['Description'], 'Status' => $s['Status'], 'ReportedBy' => $s['ReportedByName'],
            'AssignedTo' => $s['AssignedTo'], 'ResolvedAt' => DbTime::iso($s['ResolvedAt']),
            'CreatedAt' => DbTime::iso($s['CreatedAt']), 'UpdatedAt' => DbTime::iso($s['UpdatedAt'])];
    }
}
