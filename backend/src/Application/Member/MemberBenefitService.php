<?php
declare(strict_types=1);

namespace Adashe\Application\Member;

use Adashe\Application\Admin\BodyInput;
use Adashe\Application\Admin\ListQuery;
use Adashe\Application\Admin\Transactional;
use Adashe\Application\Auth\AuthContext;
use Adashe\Http\Exception\ApiException;
use Adashe\Infrastructure\Clock\DbTime;
use Adashe\Infrastructure\Persistence\AuditLogger;
use Adashe\Infrastructure\Security\Random;
use PDO;
use Psr\Clock\ClockInterface;

/**
 * Phase 7 (additive to api-v1.0) — benefits for members (Web PRD §7.7). No PRD defines these endpoints
 * (open question Q21); the programme owner decided on 2026-12-03 (PHASE7_NOTES §2):
 *   GET  /me/benefits        active catalogue items (Name, Category, Description, UnitValue, remaining StockQuantity)
 *   GET  /me/benefit-claims  the member's own claims
 *   POST /me/benefit-claims  { BenefitItemId, Quantity = 1 } → a SUBMITTED claim. Rules: KYC VERIFIED (403, same
 *                            gate as creating a Board Contribution); the item exists and is active (422). Nothing else:
 *                            stock is checked and taken by staff at FULFILLED (PATCH /admin/benefit-claims, Phase 5).
 * Audited BENEFIT_CLAIM_SUBMITTED.
 */
final class MemberBenefitService
{
    use Transactional;

    public const CATEGORIES = ['FOOD', 'FMCG', 'ELECTRONICS', 'HEALTH', 'OTHER'];   // Schema PRD benefit_item.Category
    public const CLAIM_STATUSES = ['SUBMITTED', 'APPROVED', 'FULFILLED', 'REJECTED'];
    private const QUANTITY_MAX = 1000;   // input sanity bound only (column is INT UNSIGNED)

    public function __construct(
        private readonly PDO $pdo,
        private readonly AuditLogger $audit,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @param array<string,mixed> $query category, page, per_page
     * @return array{data:list<array<string,mixed>>,meta:array<string,int>}
     */
    public function catalogue(array $query): array
    {
        $q = new ListQuery($query);
        [$page, $per] = $q->page();
        $cat = $q->enum('category', self::CATEGORIES);
        $q->check();
        $where = 'IsActive = 1' . ($cat !== null ? ' AND Category = ?' : '');
        $args = $cat !== null ? [$cat] : [];
        $c = $this->pdo->prepare("SELECT COUNT(*) FROM benefit_item WHERE $where");
        $c->execute($args);
        $st = $this->pdo->prepare("SELECT Id, Name, Category, Description, UnitValue, StockQuantity FROM benefit_item WHERE $where
                                    ORDER BY Category, Name, Id LIMIT $per OFFSET " . (($page - 1) * $per));
        $st->execute($args);
        return ['data' => array_map(fn(array $i) => [
            'Id' => (int) $i['Id'],
            'Name' => $i['Name'],
            'Category' => $i['Category'],
            'Description' => $i['Description'],
            'UnitValue' => $i['UnitValue'] === null ? null : (float) $i['UnitValue'],
            'StockQuantity' => $i['StockQuantity'] === null ? null : (int) $i['StockQuantity'],
        ], $st->fetchAll()), 'meta' => ListQuery::meta($page, $per, (int) $c->fetchColumn())];
    }

    /**
     * @param array<string,mixed> $query status, page, per_page
     * @return array{data:list<array<string,mixed>>,meta:array<string,int>}
     */
    public function claims(AuthContext $auth, array $query): array
    {
        $q = new ListQuery($query);
        [$page, $per] = $q->page();
        $status = $q->enum('status', self::CLAIM_STATUSES);
        $q->check();
        $where = 'c.PersonalIdentityId = ?' . ($status !== null ? ' AND c.Status = ?' : '');
        $args = $status !== null ? [$auth->personalIdentityId, $status] : [$auth->personalIdentityId];
        $c = $this->pdo->prepare("SELECT COUNT(*) FROM benefit_claim c WHERE $where");
        $c->execute($args);
        $st = $this->pdo->prepare($this->claimSql() . " WHERE $where ORDER BY c.Id DESC LIMIT $per OFFSET " . (($page - 1) * $per));
        $st->execute($args);
        return ['data' => array_map([self::class, 'claimView'], $st->fetchAll()), 'meta' => ListQuery::meta($page, $per, (int) $c->fetchColumn())];
    }

    /**
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function submit(AuthContext $auth, array $input, ?string $ip, ?string $userAgent): array
    {
        $in = new BodyInput($input);
        $itemId = $in->int('BenefitItemId', true, 1, PHP_INT_MAX);
        $qty = $in->has('Quantity') ? $in->int('Quantity', true, 1, self::QUANTITY_MAX) : 1;
        $in->check();

        $uuid = $this->transaction(function () use ($auth, $itemId, $qty, $ip, $userAgent): string {
            $me = $this->pdo->prepare('SELECT KycStatus FROM personal_identity WHERE Id = ? FOR UPDATE');
            $me->execute([$auth->personalIdentityId]);
            if ($me->fetchColumn() !== 'VERIFIED') {
                throw ApiException::forbidden('KYC verification is required before claiming a benefit.');
            }
            $item = $this->pdo->prepare('SELECT Id, Name, IsActive FROM benefit_item WHERE Id = ?');
            $item->execute([$itemId]);
            $i = $item->fetch();
            if ($i === false) {
                throw ApiException::validation(['BenefitItemId' => ['The selected benefit does not exist.']]);
            }
            if ((int) $i['IsActive'] !== 1) {
                throw BodyInput::rule('This benefit is no longer available.', 'BenefitItemId');
            }
            $uuid = Random::uuid();
            $now = $this->now();
            $this->pdo->prepare("INSERT INTO benefit_claim (Uuid, PersonalIdentityId, BenefitItemId, Quantity, Status, CreatedAt)
                                 VALUES (?, ?, ?, ?, 'SUBMITTED', ?)")
                ->execute([$uuid, $auth->personalIdentityId, $itemId, $qty, $now]);
            $id = (int) $this->pdo->lastInsertId();
            $this->audit->log('MEMBER', $auth->personalIdentityId, 'BENEFIT_CLAIM_SUBMITTED', 'benefit_claim', $id, null,
                ['Uuid' => $uuid, 'BenefitItemId' => $itemId, 'ItemName' => $i['Name'], 'Quantity' => $qty, 'Status' => 'SUBMITTED'], $ip, $userAgent);
            return $uuid;
        });

        $st = $this->pdo->prepare($this->claimSql() . ' WHERE c.Uuid = ?');
        $st->execute([$uuid]);
        return self::claimView($st->fetch());
    }

    private function claimSql(): string
    {
        return 'SELECT c.Uuid, c.BenefitItemId, c.Quantity, c.Status, c.Notes, c.ProcessedAt, c.CreatedAt,
                       i.Name AS ItemName, i.Category AS ItemCategory, i.UnitValue
                  FROM benefit_claim c JOIN benefit_item i ON i.Id = c.BenefitItemId';
    }

    /** @param array<string,mixed> $c @return array<string,mixed> */
    private static function claimView(array $c): array
    {
        return [
            'Uuid' => $c['Uuid'],
            'BenefitItemId' => (int) $c['BenefitItemId'],
            'ItemName' => $c['ItemName'],
            'ItemCategory' => $c['ItemCategory'],
            'UnitValue' => $c['UnitValue'] === null ? null : (float) $c['UnitValue'],
            'Quantity' => (int) $c['Quantity'],
            'Status' => $c['Status'],
            'Notes' => $c['Notes'],
            'ProcessedAt' => DbTime::iso($c['ProcessedAt']),
            'CreatedAt' => DbTime::iso($c['CreatedAt']),
        ];
    }
}
