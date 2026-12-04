<?php
declare(strict_types=1);

namespace Adashe\Application\Board;

use Adashe\Application\Auth\AuthContext;
use Adashe\Domain\Board\ReferralCodeGenerator;
use Adashe\Http\Exception\ApiException;
use Adashe\Infrastructure\Clock\DbTime;
use Adashe\Infrastructure\Persistence\AuditLogger;
use Adashe\Infrastructure\Persistence\BoardContributionRepository;
use Adashe\Infrastructure\Persistence\IdempotencyRepository;
use Adashe\Infrastructure\Queue\QueueInterface;
use Adashe\Infrastructure\Security\Random;
use Adashe\Notifications\NotificationMessage;
use Adashe\Notifications\Notifier;
use PDO;
use Psr\Clock\ClockInterface;
use Throwable;

/**
 * Phase 3 — Board Contribution create / read (Detailed Endpoints PRD §3–§4).
 *
 * POST create is the join flow (Domain Rules §3) and runs as ONE transaction with the
 * same effects as the PRD procedure sp_CreateBoardContribution (§5.2) plus placement:
 *   KYC VERIFIED (else 403)
 *   -> ReferralService::resolveSponsor (valid code = REFERRAL, invalid = 400, none = AUTO_ASSIGN)
 *   -> ContributionGate::assertPaid (no SUCCESS -> nothing is written)
 *   -> BC (L1 / Bronze-3, 5000.00, RECEIVED, ACTIVE) -> contribution_payment CONFIRMED
 *   -> REFERRAL only: referrer HasReferred=1 + referral_event
 *   -> personal_identity.TotalContributed += 5000 -> audit BC_CREATED
 *   -> PlacementService::place (direct child or BFS spillover; TotalPartnersUnder on every
 *      ancestor; placement_log; audit REFERRAL_ASSIGNED / PLACEMENT / SPILLOVER)
 *   -> bc.created email (API-First PRD §2.6)
 * The stored procedures each COMMIT internally, so chaining them could leave a
 * created-but-unplaced BC; doing it here keeps create + place atomic.
 */
final class BoardContributionService
{
    public const CONTRIBUTION_AMOUNT = 5000.00;                 // PRD: always 5000
    public const PAYMENT_METHODS = ['CASH', 'BANK_TRANSFER'];   // Detailed Endpoints PRD §4 (REINSERTION_CREDIT is system-only)
    public const STATUSES = ['PENDING_PAYMENT', 'ACTIVE', 'CYCLED_OUT', 'REINSERTED', 'SUSPENDED'];
    private const CREATE_PATH = '/api/v1/board-contributions';

    public function __construct(
        private readonly PDO $pdo,
        private readonly BoardContributionRepository $bcs,
        private readonly IdempotencyRepository $idempotency,
        private readonly AuditLogger $audit,
        private readonly Notifier $notifier,
        private readonly ClockInterface $clock,
        private readonly ReferralCodeGenerator $codes = new ReferralCodeGenerator(),
        private readonly ?QueueInterface $queue = null,   // Phase 4: progression after placement
        ?ReferralService $referrals = null,
        ?PlacementService $placement = null,
        ?ContributionGate $gate = null,
    ) {
        $this->referrals = $referrals ?? new ReferralService($bcs);
        $this->placement = $placement ?? new PlacementService($bcs, $audit);
        $this->gate = $gate ?? new DeclaredPaymentGate($bcs);
    }

    private readonly ReferralService $referrals;
    private readonly PlacementService $placement;
    private readonly ContributionGate $gate;

    // ================================================================ create

    /**
     * @param array<string,mixed> $input
     * @return array{status:int,body:string,replayed:bool}
     */
    public function create(AuthContext $auth, array $input, string $idempotencyKey, ?string $ip, ?string $userAgent): array
    {
        $key = strtolower(trim($idempotencyKey));
        if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $key)) {
            throw ApiException::validation(['Idempotency-Key' => ['The Idempotency-Key header is required and must be a UUID.']]);
        }
        $in = $this->validateCreate($input);
        $requestHash = hash('sha256', json_encode(['POST', self::CREATE_PATH, $in], JSON_THROW_ON_ERROR));

        // Lock order: placement lock FIRST, then row locks -> no lock-order deadlocks.
        // Every create places the BC now (referral or auto-assign), so every create takes the lock.
        $locked = $this->bcs->acquirePlacementLock();
        if (!$locked) {
            throw new ApiException(503, 'SERVICE_UNAVAILABLE', 'Placement is busy. Please retry with the same Idempotency-Key.');
        }
        $placement = null;
        $this->pdo->beginTransaction();
        try {
            $now = DbTime::format($this->clock->now());

            // 1. Idempotency: reserve the key (a concurrent duplicate waits here).
            if (!$this->idempotency->reserve($auth->personalIdentityId, $key, 'POST', self::CREATE_PATH, $requestHash, $now)) {
                $this->pdo->rollBack();
                return $this->replay($auth->personalIdentityId, $key, $requestHash);
            }

            // 2. KYC gate (REQ-API-BC-01; Domain Rules §2 step 2).
            $me = $this->lockIdentity($auth->personalIdentityId);
            if ($me['KycStatus'] !== 'VERIFIED') {
                throw ApiException::forbidden('KYC verification is required before creating a Board Contribution.');
            }

            // 3. Sponsor: referral code (400 if invalid/inactive) or automatic assignment (Domain Rules §4).
            $decision = $this->referrals->resolveSponsor($in['ReferralCode'], $auth->personalIdentityId);

            // 4. Payment gate: nothing is created or placed unless the payment is SUCCESS (Domain Rules §2).
            $this->gate->assertPaid($auth->personalIdentityId, $in['PaymentMethod'], $in['PaymentReference']);

            // 5. Create BC + payment + referral side-effects + totals.
            //    Only a code the member typed is a referral: auto-assign never sets ReferredByBcId / HasReferred.
            $referredBy = $decision->referredByBcId();
            $uuid = Random::uuid();
            $code = $this->newReferralCode();
            $bcId = $this->bcs->insert($uuid, $auth->personalIdentityId, $code, $referredBy, $now);
            $this->bcs->insertPayment(Random::uuid(), $bcId, $auth->personalIdentityId, $in['PaymentMethod'], $in['PaymentReference'], $now);
            if ($referredBy !== null) {
                $this->bcs->markReferrerAndRecordEvent($referredBy, $bcId, $now);
            }
            $this->bcs->addToTotalContributed($auth->personalIdentityId, $now);
            $this->audit->log('MEMBER', $auth->personalIdentityId, 'BC_CREATED', 'board_contribution', $bcId, null, [
                'ReferredByBcId' => $referredBy,
                'PaymentMethod' => $in['PaymentMethod'],
                'ContributionAmount' => self::CONTRIBUTION_AMOUNT,
            ], $ip, $userAgent);

            // 6. Placement: direct child of the sponsor, or breadth-first spillover (Domain Rules §5.1).
            $placement = $this->placement->place($bcId, $auth->personalIdentityId, $decision, $now, $ip, $userAgent);

            // 7. Response (stored verbatim for idempotent replay).
            $created = $this->bcs->findByUuid($uuid);
            $body = self::encode(['data' => [
                'Uuid' => $created['Uuid'],
                'ReferralCode' => $created['ReferralCode'],
                'CycleNumber' => (int) $created['CycleNumber'],
                'CurrentLevel' => $created['CurrentLevel'],
                'BoardName' => $created['BoardName'],
                'Status' => $created['Status'],
                'ContributionStatus' => $created['ContributionStatus'],
                'ContributionAmount' => (float) $created['ContributionAmount'],
                'CreatedAt' => DbTime::iso($created['CreatedAt']),
            ]]);
            $this->idempotency->complete($auth->personalIdentityId, $key, 201, $body, $uuid);

            // 8. bc.created email (API-First PRD §2.6 "Board Contribution activated").
            if (!empty($me['Email'])) {
                $this->notifier->queue($auth->personalIdentityId, new NotificationMessage(
                    channel: 'email',
                    to: (string) $me['Email'],
                    templateKey: 'bc.created',
                    templateData: [
                        'FullName' => $me['FullName'],
                        'ReferralCode' => $created['ReferralCode'],
                        'BoardName' => $created['BoardName'],
                        'CycleNumber' => (int) $created['CycleNumber'],
                        'ContributionAmount' => '₦' . number_format(self::CONTRIBUTION_AMOUNT, 2),
                        'Subject' => 'Your Board Contribution is active',
                    ],
                    subject: 'Your Board Contribution is active',
                    meta: ['board_contribution_id' => $bcId],
                ), 'Board Contribution activated.');
            }

            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();   // also releases the idempotency reservation
            }
            throw $e;
        } finally {
            if ($locked) {
                $this->bcs->releasePlacementLock();
            }
        }

        // 9. Phase 4: every ancestor gained a partner -> progression engine (background job).
        //    Pushed only after the BC is committed and the placement lock is released; a job failure
        //    is logged by the queue runner and never turns this committed 201 into an error.
        if ($placement?->placementParentBcId !== null && $this->queue !== null) {
            $this->queue->push(new BoardProgressionJob($bcId));
        }
        return ['status' => 201, 'body' => $body, 'replayed' => false];
    }

    // ================================================================= reads

    /** @return array<string,mixed> */
    public function get(AuthContext $auth, string $uuid): array
    {
        $bc = $this->ownedOr404($auth, $uuid);
        $link = function (mixed $id): ?array {
            $s = $this->bcs->summary($id === null ? null : (int) $id);
            return $s === null ? null : ['Uuid' => $s['Uuid'], 'ReferralCode' => $s['ReferralCode']];
        };
        $from = $this->bcs->summary($bc['ReinsertedFromBcId'] === null ? null : (int) $bc['ReinsertedFromBcId']);

        return [
            'Uuid' => $bc['Uuid'],
            'ReferralCode' => $bc['ReferralCode'],
            'CycleNumber' => (int) $bc['CycleNumber'],
            'CurrentLevel' => $bc['CurrentLevel'],
            'BoardName' => $bc['BoardName'],
            'Status' => $bc['Status'],
            'ContributionStatus' => $bc['ContributionStatus'],
            'HasReferred' => (bool) $bc['HasReferred'],
            'ReferralBonusPaid' => (bool) $bc['ReferralBonusPaid'],
            'TotalPartnersUnder' => (int) $bc['TotalPartnersUnder'],
            'Upline' => $link($bc['UplineBcId']),
            'LeftChild' => $link($bc['LeftChildBcId']),
            'RightChild' => $link($bc['RightChildBcId']),
            'CreatedAt' => DbTime::iso($bc['CreatedAt']),
            'ReinsertedFrom' => $from === null ? null : ['Uuid' => $from['Uuid'], 'CycleNumber' => (int) $from['CycleNumber']],
        ];
    }

    /** REQ-API-BC-02: ContributionStatus + ReinsertionStatus in one payload. @return array<string,mixed> */
    public function status(AuthContext $auth, string $uuid): array
    {
        $bc = $this->ownedOr404($auth, $uuid);
        $s = $this->bcs->status((int) $bc['Id']) ?? throw ApiException::notFound('Board Contribution not found.');
        return [
            'BoardContributionUuid' => $s['Uuid'],
            'CycleNumber' => (int) $s['CycleNumber'],
            'CurrentLevel' => $s['CurrentLevel'],
            'BoardName' => $s['BoardName'],
            'ContributionStatus' => $s['ContributionStatus'],
            'ContributionReceivedAt' => DbTime::iso($s['ContributionReceivedAt']),
            'Status' => $s['Status'],
            'ReinsertionStatus' => $s['ReinsertionStatus'],
            'ReinsertionFee' => $s['ReinsertionFee'] === null ? null : (float) $s['ReinsertionFee'],
            'ReinsertedAt' => DbTime::iso($s['ReinsertedAt']),
            'ReinsertedToBcUuid' => $s['ReinsertedToBcUuid'],
        ];
    }

    /**
     * @param array<string,mixed> $query
     * @return array{data:list<array<string,mixed>>,meta:array{page:int,per_page:int,total:int,total_pages:int}}
     */
    public function listMine(AuthContext $auth, array $query): array
    {
        $errors = [];
        $status = isset($query['status']) && $query['status'] !== '' ? strtoupper((string) $query['status']) : null;
        if ($status !== null && !in_array($status, self::STATUSES, true)) {
            $errors['status'] = ['The status must be one of: ' . implode(', ', self::STATUSES) . '.'];
        }
        $page = self::intParam($query, 'page', 1);
        $perPage = self::intParam($query, 'per_page', 20);
        if ($page === null || $page < 1) {
            $errors['page'] = ['The page must be an integer >= 1.'];
        }
        if ($perPage === null || $perPage < 1 || $perPage > 100) {
            $errors['per_page'] = ['The per_page must be an integer between 1 and 100.'];   // API-First PRD §3: max 100
        }
        if ($errors !== []) {
            throw ApiException::validation($errors);
        }

        $result = $this->bcs->listForIdentity($auth->personalIdentityId, $status, $page, $perPage);
        return [
            'data' => array_map(fn(array $r) => [
                'Uuid' => $r['Uuid'],
                'ReferralCode' => $r['ReferralCode'],
                'CycleNumber' => (int) $r['CycleNumber'],
                'CurrentLevel' => $r['CurrentLevel'],
                'BoardName' => $r['BoardName'],
                'Status' => $r['Status'],
                'ContributionStatus' => $r['ContributionStatus'],
                'HasReferred' => (bool) $r['HasReferred'],
                'TotalPartnersUnder' => (int) $r['TotalPartnersUnder'],
                'CreatedAt' => DbTime::iso($r['CreatedAt']),
            ], $result['rows']),
            'meta' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $result['total'],
                'total_pages' => (int) ceil($result['total'] / $perPage),
            ],
        ];
    }

    // =============================================================== helpers

    /** @param array<string,mixed> $in @return array{PaymentMethod:string,PaymentReference:?string,ReferralCode:?string} */
    private function validateCreate(array $in): array
    {
        $errors = [];
        $method = $in['PaymentMethod'] ?? null;
        if (!is_string($method) || !in_array($method, self::PAYMENT_METHODS, true)) {
            $errors['PaymentMethod'] = ['The PaymentMethod must be one of: ' . implode(', ', self::PAYMENT_METHODS) . '.'];
        }

        $ref = $in['PaymentReference'] ?? null;
        if ($ref !== null && !is_string($ref)) {
            $errors['PaymentReference'] = ['The PaymentReference must be a string.'];
            $ref = null;
        }
        $ref = $ref === null || trim($ref) === '' ? null : trim($ref);
        if ($method === 'BANK_TRANSFER' && $ref === null) {
            $errors['PaymentReference'] = ['The PaymentReference is required for BANK_TRANSFER.'];
        } elseif ($ref !== null && !preg_match('#^[A-Za-z0-9][A-Za-z0-9 ._/\-]{2,99}$#', $ref)) {
            $errors['PaymentReference'] = ['The PaymentReference must be 3–100 letters, digits, spaces or . _ / -'];
        }

        $code = $in['ReferralCode'] ?? null;
        if ($code !== null && !is_string($code)) {
            $errors['ReferralCode'] = ['The ReferralCode must be a string.'];
            $code = null;
        }
        // A code in the wrong format is simply an invalid code: ReferralService rejects it with 400.
        $code = $code === null || trim($code) === '' ? null : ReferralCodeGenerator::normalise($code);
        if ($code !== null && mb_strlen($code) > 100) {
            $code = mb_substr($code, 0, 100);   // bounded lookup; still matches nothing
        }

        if ($errors !== []) {
            throw ApiException::validation($errors);
        }
        return ['PaymentMethod' => (string) $method, 'PaymentReference' => $ref, 'ReferralCode' => $code];
    }

    /** @return array{status:int,body:string,replayed:bool} */
    private function replay(int $personalIdentityId, string $key, string $requestHash): array
    {
        $row = $this->idempotency->find($personalIdentityId, $key);
        if ($row === null || !hash_equals((string) $row['RequestHash'], $requestHash)) {
            throw ApiException::conflict(['Idempotency-Key' => ['This Idempotency-Key was already used with a different request.']],
                'Idempotency-Key already used.');
        }
        if ($row['ResponseStatus'] === null || $row['ResponseBody'] === null) {
            throw ApiException::conflict(['Idempotency-Key' => ['A request with this Idempotency-Key is still being processed.']],
                'Idempotency-Key already used.');
        }
        return ['status' => (int) $row['ResponseStatus'], 'body' => (string) $row['ResponseBody'], 'replayed' => true];
    }

    /** @return array<string,mixed> */
    private function lockIdentity(int $id): array
    {
        $q = $this->pdo->prepare('SELECT Id, FullName, Email, KycStatus, AccountStatus FROM personal_identity WHERE Id = ? AND DeletedAt IS NULL FOR UPDATE');
        $q->execute([$id]);
        return $q->fetch() ?: throw ApiException::unauthenticated();
    }

    private function newReferralCode(): string
    {
        for ($i = 0; $i < 5; $i++) {
            $code = $this->codes->generate();
            if (!$this->bcs->referralCodeExists($code)) {
                return $code;   // uq_bc_referral still guards the insert
            }
        }
        throw new \RuntimeException('Could not generate a unique referral code.');
    }

    /** @return array<string,mixed> */
    private function ownedOr404(AuthContext $auth, string $uuid): array
    {
        $bc = preg_match('/^[0-9a-fA-F-]{36}$/', $uuid) ? $this->bcs->findByUuid(strtolower($uuid)) : null;
        // Another member's BC is reported as not found (no existence leak).
        if ($bc === null || (int) $bc['PersonalIdentityId'] !== $auth->personalIdentityId) {
            throw ApiException::notFound('Board Contribution not found.');
        }
        return $bc;
    }

    /** @param array<string,list<string>> $details */
    private static function rule(string $message, array $details): ApiException
    {
        return new ApiException(422, 'BUSINESS_RULE_VIOLATION', $message, $details);
    }

    /** @param array<string,mixed> $q */
    private static function intParam(array $q, string $name, int $default): ?int
    {
        if (!isset($q[$name]) || $q[$name] === '') {
            return $default;
        }
        return is_string($q[$name]) && ctype_digit($q[$name]) ? (int) $q[$name] : null;
    }

    /** @param array<string,mixed> $payload */
    private static function encode(array $payload): string
    {
        return json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    }
}
