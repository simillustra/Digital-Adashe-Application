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
 * Detailed Endpoints PRD §8 — Benefits catalogue + benefit claims (MEMBER_WELFARE).
 * Claim workflow (Admin Web PRD §8 "approve / fulfil / reject"):
 *   SUBMITTED → APPROVED | REJECTED,  APPROVED → FULFILLED | REJECTED.
 * FULFILLED takes the quantity out of StockQuantity (when the item tracks stock).
 * Every status change queues benefit.claim_update to the member.
 */
final class BenefitService
{
    use Transactional;

    public const CATEGORIES = ['FOOD', 'FMCG', 'ELECTRONICS', 'HEALTH', 'OTHER'];
    public const CLAIM_STATUSES = ['SUBMITTED', 'APPROVED', 'FULFILLED', 'REJECTED'];
    private const TRANSITIONS = [
        'SUBMITTED' => ['APPROVED', 'REJECTED'],
        'APPROVED' => ['FULFILLED', 'REJECTED'],
        'FULFILLED' => [],
        'REJECTED' => [],
    ];

    public function __construct(
        private readonly PDO $pdo,
        private readonly AuditLogger $audit,
        private readonly Notifier $notifier,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * GET /admin/benefits — Query: category, is_active, page, per_page
     * @param array<string,mixed> $query
     * @return array{data:list<array<string,mixed>>,meta:array<string,int>}
     */
    public function items(array $query): array
    {
        $q = new ListQuery($query);
        [$page, $per] = $q->page();
        $cat = $q->enum('category', self::CATEGORIES);
        $active = $q->bool('is_active');
        $q->check();
        $where = ['1=1'];
        $args = [];
        if ($cat !== null) {
            $where[] = 'Category = ?';
            $args[] = $cat;
        }
        if ($active !== null) {
            $where[] = 'IsActive = ?';
            $args[] = $active ? 1 : 0;
        }
        $w = implode(' AND ', $where);
        $c = $this->pdo->prepare("SELECT COUNT(*) FROM benefit_item WHERE $w");
        $c->execute($args);
        $st = $this->pdo->prepare("SELECT * FROM benefit_item WHERE $w ORDER BY Name, Id LIMIT $per OFFSET " . (($page - 1) * $per));
        $st->execute($args);
        return ['data' => array_map([$this, 'itemView'], $st->fetchAll()), 'meta' => ListQuery::meta($page, $per, (int) $c->fetchColumn())];
    }

    /**
     * POST /admin/benefits — { Name, Category, Description, UnitValue, StockQuantity }
     * @param array<string,mixed> $in
     * @return array<string,mixed>
     */
    public function createItem(AdminContext $admin, array $in, ?string $ip, ?string $ua): array
    {
        $b = new BodyInput($in);
        $name = $b->string('Name', true, 150, 2);
        $cat = $b->enum('Category', true, self::CATEGORIES);
        $desc = $b->string('Description', false, 2000);
        $value = $b->money('UnitValue', false);
        $stock = $b->int('StockQuantity', false, 0, 10_000_000);
        $active = $b->bool('IsActive', false);
        $b->check();

        return $this->transaction(function () use ($admin, $name, $cat, $desc, $value, $stock, $active, $ip, $ua): array {
            $this->pdo->prepare('INSERT INTO benefit_item (Name, Category, Description, UnitValue, StockQuantity, IsActive) VALUES (?, ?, ?, ?, ?, ?)')
                ->execute([$name, $cat, $desc, $value, $stock, $active === false ? 0 : 1]);
            $id = (int) $this->pdo->lastInsertId();
            $this->audit->log('ADMIN', $admin->adminUserId, 'BENEFIT_ITEM_CREATED', 'benefit_item', $id, null,
                ['Name' => $name, 'Category' => $cat, 'UnitValue' => $value, 'StockQuantity' => $stock], $ip, $ua);
            $q = $this->pdo->prepare('SELECT * FROM benefit_item WHERE Id = ?');
            $q->execute([$id]);
            return $this->itemView($q->fetch());
        });
    }

    /**
     * GET /admin/benefit-claims — Query: status, page, per_page
     * @param array<string,mixed> $query
     * @return array{data:list<array<string,mixed>>,meta:array<string,int>}
     */
    public function claims(array $query): array
    {
        $q = new ListQuery($query);
        [$page, $per] = $q->page();
        $status = $q->enum('status', self::CLAIM_STATUSES);
        $q->check();
        $w = $status === null ? '1=1' : 'c.Status = ?';
        $args = $status === null ? [] : [$status];
        $cnt = $this->pdo->prepare("SELECT COUNT(*) FROM benefit_claim c WHERE $w");
        $cnt->execute($args);
        $st = $this->pdo->prepare($this->claimSql() . " WHERE $w ORDER BY c.Id DESC LIMIT $per OFFSET " . (($page - 1) * $per));
        $st->execute($args);
        return ['data' => array_map([$this, 'claimView'], $st->fetchAll()), 'meta' => ListQuery::meta($page, $per, (int) $cnt->fetchColumn())];
    }

    /**
     * PATCH /admin/benefit-claims/{uuid} — { Status: APPROVED|FULFILLED|REJECTED, Notes }
     * "Status change queues benefit.claim_update notification."
     * @param array<string,mixed> $in
     * @return array<string,mixed>
     */
    public function updateClaim(AdminContext $admin, string $uuid, array $in, ?string $ip, ?string $ua): array
    {
        $b = new BodyInput($in);
        $status = $b->enum('Status', true, ['APPROVED', 'FULFILLED', 'REJECTED']);
        $notes = $b->string('Notes', $status === 'REJECTED', 255, $status === 'REJECTED' ? 3 : 1);
        $b->check();

        $claim = $this->transaction(function () use ($admin, $uuid, $status, $notes, $ip, $ua): array {
            $q = $this->pdo->prepare('SELECT * FROM benefit_claim WHERE Uuid = ? FOR UPDATE');
            $q->execute([strtolower($uuid)]);
            $c = $q->fetch() ?: throw ApiException::notFound('Benefit claim not found.');
            $from = (string) $c['Status'];
            if (!in_array($status, self::TRANSITIONS[$from] ?? [], true)) {
                throw BodyInput::rule("A benefit claim cannot move from $from to $status.");
            }
            if ($status === 'FULFILLED') {
                $i = $this->pdo->prepare('SELECT StockQuantity FROM benefit_item WHERE Id = ? FOR UPDATE');
                $i->execute([$c['BenefitItemId']]);
                $stock = $i->fetchColumn();
                if ($stock !== null && (int) $stock < (int) $c['Quantity']) {
                    throw BodyInput::rule("Not enough stock to fulfil this claim (in stock: $stock, claimed: {$c['Quantity']}).");
                }
                if ($stock !== null) {
                    $this->pdo->prepare('UPDATE benefit_item SET StockQuantity = StockQuantity - ? WHERE Id = ?')->execute([(int) $c['Quantity'], $c['BenefitItemId']]);
                }
            }
            $this->pdo->prepare('UPDATE benefit_claim SET Status = ?, Notes = COALESCE(?, Notes), ProcessedBy = ?, ProcessedAt = ? WHERE Id = ?')
                ->execute([$status, $notes, $admin->adminUserId, $this->now(), $c['Id']]);
            $this->audit->log('ADMIN', $admin->adminUserId, 'BENEFIT_CLAIM_' . $status, 'benefit_claim', (int) $c['Id'],
                ['Status' => $from], ['Status' => $status, 'Notes' => $notes], $ip, $ua);
            $st = $this->pdo->prepare($this->claimSql() . ' WHERE c.Id = ?');
            $st->execute([$c['Id']]);
            return $st->fetch();
        });

        if (!empty($claim['Email'])) {
            $this->notifier->queue((int) $claim['PersonalIdentityId'], new NotificationMessage(
                channel: 'email', to: (string) $claim['Email'], templateKey: 'benefit.claim_update',
                templateData: ['FullName' => $claim['MemberName'], 'ItemName' => $claim['ItemName'], 'Quantity' => (int) $claim['Quantity'],
                    'Status' => $status, 'Notes' => $notes, 'Subject' => 'Update on your benefit claim'],
                subject: 'Update on your benefit claim', meta: ['benefit_claim_id' => (int) $claim['Id']],
            ), sprintf('Benefit claim for %s is now %s.', $claim['ItemName'], $status));
        }
        return $this->claimView($claim);
    }

    // ---------------------------------------------------------------- helpers

    private function claimSql(): string
    {
        return 'SELECT c.*, p.Uuid AS PiUuid, p.FullName AS MemberName, p.Email, i.Name AS ItemName, i.Category AS ItemCategory,
                       a.FullName AS ProcessedByName
                  FROM benefit_claim c JOIN personal_identity p ON p.Id = c.PersonalIdentityId
                  JOIN benefit_item i ON i.Id = c.BenefitItemId LEFT JOIN admin_user a ON a.Id = c.ProcessedBy';
    }

    /** @param array<string,mixed> $i @return array<string,mixed> */
    private function itemView(array $i): array
    {
        return ['Id' => (int) $i['Id'], 'Name' => $i['Name'], 'Category' => $i['Category'], 'Description' => $i['Description'],
            'UnitValue' => $i['UnitValue'] === null ? null : (float) $i['UnitValue'],
            'StockQuantity' => $i['StockQuantity'] === null ? null : (int) $i['StockQuantity'],
            'IsActive' => (bool) $i['IsActive'], 'CreatedAt' => DbTime::iso($i['CreatedAt']), 'UpdatedAt' => DbTime::iso($i['UpdatedAt'])];
    }

    /** @param array<string,mixed> $c @return array<string,mixed> */
    private function claimView(array $c): array
    {
        return ['Uuid' => $c['Uuid'], 'PersonalIdentityUuid' => $c['PiUuid'], 'MemberName' => $c['MemberName'],
            'BenefitItemId' => (int) $c['BenefitItemId'], 'ItemName' => $c['ItemName'], 'ItemCategory' => $c['ItemCategory'],
            'Quantity' => (int) $c['Quantity'], 'Status' => $c['Status'], 'Notes' => $c['Notes'],
            'ProcessedBy' => $c['ProcessedByName'], 'ProcessedAt' => DbTime::iso($c['ProcessedAt']), 'CreatedAt' => DbTime::iso($c['CreatedAt'])];
    }
}
