<?php
declare(strict_types=1);

namespace Adashe\Http\Controller;

use Adashe\Application\Admin\AuditLogService;
use Adashe\Application\Admin\Permissions;
use Adashe\Application\Admin\SettingsService;
use Adashe\Application\Admin\StaffService;
use Adashe\Http\JsonResponder;
use PDO;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/** Teams (staff users, roles), audit log, settings, queue health. */
final class AdminSystemController
{
    use AdminRequest;

    public function __construct(
        private readonly StaffService $staff,
        private readonly AuditLogService $auditLogs,
        private readonly SettingsService $settings,
        private readonly PDO $pdo,
        private readonly string $queueDriver,
        private readonly JsonResponder $responder,
    ) {
    }

    public function listStaff(ServerRequestInterface $r): ResponseInterface
    {
        $res = $this->staff->list($r->getQueryParams());
        return $this->responder->collection($res['data'], $res['meta']);
    }

    public function showStaff(ServerRequestInterface $r): ResponseInterface
    {
        return $this->responder->data($this->staff->detail($this->uuid($r)));
    }

    public function inviteStaff(ServerRequestInterface $r): ResponseInterface
    {
        return $this->responder->data($this->staff->invite($this->admin($r), $this->body($r), $this->ip($r), $this->ua($r)), 201)
            ->withHeader('Cache-Control', 'no-store');
    }

    public function updateStaff(ServerRequestInterface $r): ResponseInterface
    {
        return $this->responder->data($this->staff->update($this->admin($r), $this->uuid($r), $this->body($r), $this->ip($r), $this->ua($r)));
    }

    public function resetStaffPassword(ServerRequestInterface $r): ResponseInterface
    {
        return $this->responder->data($this->staff->resetPassword($this->admin($r), $this->uuid($r), $this->ip($r), $this->ua($r)))
            ->withHeader('Cache-Control', 'no-store');
    }

    public function roles(ServerRequestInterface $r): ResponseInterface
    {
        $permissions = [];
        foreach (Permissions::MAP as $key => $p) {
            $permissions[] = ['Permission' => $key, 'Group' => $p['group'], 'Description' => $p['description'], 'Roles' => $p['roles']];
        }
        return $this->responder->data(['Roles' => Permissions::matrix(), 'Permissions' => $permissions]);
    }

    public function auditLogs(ServerRequestInterface $r): ResponseInterface
    {
        $res = $this->auditLogs->search($this->admin($r), $r->getQueryParams(), $this->ip($r), $this->ua($r));
        if ($res['format'] === 'csv') {
            $cols = ['Id', 'CreatedAt', 'ActorType', 'ActorId', 'ActorName', 'Action', 'EntityType', 'EntityId', 'IpAddress', 'UserAgent', 'OldValues', 'NewValues'];
            return $this->responder->csv('adashe-audit-log-' . gmdate('Ymd-His') . '.csv', $cols, $res['data']);
        }
        return $this->responder->collection($res['data'], $res['meta']);
    }

    public function listSettings(ServerRequestInterface $r): ResponseInterface
    {
        return $this->responder->data($this->settings->list());
    }

    public function updateSetting(ServerRequestInterface $r): ResponseInterface
    {
        return $this->responder->data($this->settings->update($this->admin($r), (string) $r->getAttribute('key'), $this->body($r), $this->ip($r), $this->ua($r)));
    }

    /** GET /health/queue — "Returns queue depths and failed job counts" (notification jobs are the persisted queue). */
    public function queueHealth(ServerRequestInterface $r): ResponseInterface
    {
        $row = $this->pdo->query("SELECT SUM(Status = 'QUEUED') AS Queued, SUM(Status = 'FAILED') AS Failed, SUM(Status = 'SENT') AS Sent,
                                         MIN(CASE WHEN Status = 'QUEUED' THEN CreatedAt END) AS OldestQueuedAt
                                    FROM notification")->fetch();
        return $this->responder->data([
            'Driver' => $this->queueDriver,
            'Queues' => [[
                'Name' => 'notifications',
                'Pending' => (int) $row['Queued'],
                'Failed' => (int) $row['Failed'],
                'Sent' => (int) $row['Sent'],
                'OldestPendingAt' => \Adashe\Infrastructure\Clock\DbTime::iso($row['OldestQueuedAt']),
            ]],
        ]);
    }
}
