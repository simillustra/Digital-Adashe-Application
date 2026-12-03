<?php
declare(strict_types=1);

namespace Adashe\Application\Admin;

use Adashe\Infrastructure\Clock\DbTime;
use Adashe\Infrastructure\Persistence\AuditLogger;
use PDO;

/**
 * GET /admin/audit-logs — Admin Web PRD §11: "Filters: date range, actor, action type, entity … Export for compliance".
 * Query: from, to (date or ISO date-time), actor_type (MEMBER|ADMIN|SYSTEM), actor_id, action, entity_type, entity_id,
 *        page, per_page, format=json|csv. A CSV export is itself audited (AUDIT_LOG_EXPORTED).
 */
final class AuditLogService
{
    public const EXPORT_MAX_ROWS = 50000;

    public function __construct(private readonly PDO $pdo, private readonly AuditLogger $audit)
    {
    }

    /**
     * @param array<string,mixed> $query
     * @return array{format:string,data:list<array<string,mixed>>,meta:array<string,int>}
     */
    public function search(AdminContext $admin, array $query, ?string $ip, ?string $ua): array
    {
        $q = new ListQuery($query);
        $format = $q->enum('format', ['json', 'csv']) ?? 'json';
        [$page, $per] = $q->page();
        $filters = [
            'a.CreatedAt >= ?' => $q->date('from'),
            'a.CreatedAt <= ?' => $q->date('to', true),
            'a.ActorType = ?' => $q->enum('actor_type', ['MEMBER', 'ADMIN', 'SYSTEM']),
            'a.ActorId = ?' => $q->int('actor_id', null, 1, PHP_INT_MAX >> 1),
            'a.Action = ?' => ($a = $q->string('action', 80)) === null ? null : strtoupper($a),
            'a.EntityType = ?' => $q->string('entity_type', 50),
            'a.EntityId = ?' => $q->int('entity_id', null, 1, PHP_INT_MAX >> 1),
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
        $c = $this->pdo->prepare("SELECT COUNT(*) FROM audit_log a WHERE $w");
        $c->execute($args);
        $total = (int) $c->fetchColumn();

        $limit = $format === 'csv' ? 'LIMIT ' . self::EXPORT_MAX_ROWS : "LIMIT $per OFFSET " . (($page - 1) * $per);
        $st = $this->pdo->prepare(
            "SELECT a.*, CASE a.ActorType WHEN 'ADMIN' THEN au.FullName WHEN 'MEMBER' THEN pi.FullName ELSE NULL END AS ActorName
               FROM audit_log a
               LEFT JOIN admin_user au ON a.ActorType = 'ADMIN' AND au.Id = a.ActorId
               LEFT JOIN personal_identity pi ON a.ActorType = 'MEMBER' AND pi.Id = a.ActorId
              WHERE $w ORDER BY a.Id DESC $limit"
        );
        $st->execute($args);
        $data = array_map(fn($r) => [
            'Id' => (int) $r['Id'], 'CreatedAt' => DbTime::iso($r['CreatedAt']), 'ActorType' => $r['ActorType'],
            'ActorId' => $r['ActorId'] === null ? null : (int) $r['ActorId'], 'ActorName' => $r['ActorName'],
            'Action' => $r['Action'], 'EntityType' => $r['EntityType'], 'EntityId' => $r['EntityId'] === null ? null : (int) $r['EntityId'],
            'IpAddress' => $r['IpAddress'], 'UserAgent' => $r['UserAgent'],
            'OldValues' => $r['OldValues'] === null ? null : json_decode((string) $r['OldValues'], true),
            'NewValues' => $r['NewValues'] === null ? null : json_decode((string) $r['NewValues'], true),
        ], $st->fetchAll());

        if ($format === 'csv') {
            $this->audit->log('ADMIN', $admin->adminUserId, 'AUDIT_LOG_EXPORTED', 'audit_log', null, null,
                ['Rows' => count($data), 'Filters' => array_filter($query, fn($k) => $k !== 'format', ARRAY_FILTER_USE_KEY)], $ip, $ua);
        }
        return ['format' => $format, 'data' => $data, 'meta' => ListQuery::meta($format === 'csv' ? 1 : $page, $format === 'csv' ? max(1, count($data)) : $per, $total)];
    }
}
