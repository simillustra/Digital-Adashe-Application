<?php
declare(strict_types=1);

namespace Adashe\Application\Payment;

use Adashe\Application\Auth\AuthContext;
use Adashe\Application\Board\BoardContributionService;
use Adashe\Application\Board\BoardProgressionJob;
use Adashe\Application\Board\PaymentIntentGate;
use Adashe\Domain\Payment\InvalidWebhookSignature;
use Adashe\Domain\Payment\Money;
use Adashe\Domain\Payment\PaymentIntent;
use Adashe\Domain\Payment\PaymentProviderException;
use Adashe\Domain\Payment\PaymentResult;
use Adashe\Domain\Board\ReferralCodeGenerator;
use Adashe\Http\Exception\ApiException;
use Adashe\Infrastructure\Clock\DbTime;
use Adashe\Infrastructure\Persistence\AuditLogger;
use Adashe\Infrastructure\Persistence\BoardContributionRepository;
use Adashe\Infrastructure\Persistence\LedgerRepository;
use Adashe\Infrastructure\Persistence\PaymentIntentRepository;
use Adashe\Infrastructure\Queue\QueueInterface;
use Adashe\Infrastructure\Security\Random;
use Adashe\Notifications\NotificationMessage;
use Adashe\Notifications\Notifier;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PDOException;
use Psr\Clock\ClockInterface;
use Throwable;

/**
 * Phase 3B — contribution pay-in (Payments PRD §3, §7.1; Domain Rules §2–§3, §8).
 *
 *   quote     BaseAmount 5000 + configured fees (ContributionQuoteService)
 *   initiate  KYC VERIFIED, optional ReferralCode checked BEFORE paying, payment_intent PENDING with an
 *             ExpiresAt (TTL setting), then the adapter returns the hosted checkout URL. Idempotent per
 *             (member, IdempotencyKey).
 *   verify    member-triggered: asks the PROVIDER (never trusts the client) and settles
 *   webhook   signature verified by the adapter, then settles
 *   settle    the ONE place a payment becomes SUCCESS. Idempotent (row lock + Status check + unique keys):
 *             a duplicate webhook or verify changes nothing. On SUCCESS, in one transaction under the
 *             placement lock:
 *               intent SUCCESS -> ledger CONTRIBUTION_PAYIN credit (+ FEE debit) -> audit PAYMENT_SUCCEEDED
 *               -> payment.received -> BoardContributionService::createForPayment (contribution_payment
 *               CONFIRMED, BC ACTIVE, PlacementService) -> intent linked to the BC + CONTRIBUTION_SETTLEMENT
 *               debit -> bc.created
 *             If the BC cannot be created at that moment (KYC revoked, referral code no longer valid,
 *             no eligible slot), the payment still stays SUCCESS (the money was collected), the BC part is
 *             rolled back to a savepoint and audited PAYMENT_BC_DEFERRED; the member finishes with
 *             POST /board-contributions { PaymentIntentUuid }. A payment is never lost or double used.
 *
 * Refused as payment (no BC, Domain Rules §6.1 "unpaid → no active placed BC"):
 *   FAILED / CANCELLED; an amount or currency that differs from the intent (AMOUNT_MISMATCH);
 *   money collected after ExpiresAt (PAID_AFTER_EXPIRY: "expired ≠ paid", flagged for Treasurer review).
 */
final class PaymentService
{
    private const PURPOSE = 'CONTRIBUTION';

    public function __construct(
        private readonly PDO $pdo,
        private readonly PaymentIntentRepository $intents,
        private readonly LedgerRepository $ledger,
        private readonly BoardContributionRepository $bcs,
        private readonly BoardContributionService $boards,
        private readonly PayInAdapterRegistry $adapters,
        private readonly ContributionQuoteService $quotes,
        private readonly AuditLogger $audit,
        private readonly Notifier $notifier,
        private readonly ClockInterface $clock,
        private readonly ?QueueInterface $queue = null,
        private readonly ?string $callbackUrl = null,
    ) {
        $this->gate = new PaymentIntentGate($intents, $ledger);
    }

    private readonly PaymentIntentGate $gate;

    // =============================================================== quote

    /** POST /payments/contribution/quote. @return array<string,mixed> */
    public function quote(): array
    {
        $q = $this->quotes->contributionQuote();
        return self::quoteView($q) + ['Providers' => array_map(fn(string $n) => [
            'Provider' => $n, 'Methods' => $this->adapters->get($n)->supportsMethods()], $this->adapters->names())];
    }

    // ============================================================ initiate

    /**
     * POST /payments/contribution/initiate { Provider, Method?, IdempotencyKey, ReferralCode? }
     * @param array<string,mixed> $in
     * @return array{status:int,data:array<string,mixed>,replayed:bool}
     */
    public function initiate(AuthContext $auth, array $in, string $headerKey, ?string $ip, ?string $ua): array
    {
        $v = $this->validateInitiate($in, $headerKey);
        $adapter = $this->adapters->get($v['Provider']);

        $existing = $this->intents->findByIdempotencyKey($auth->personalIdentityId, $v['IdempotencyKey']);
        if ($existing !== null) {
            return $this->replayInitiate($existing, $v);
        }

        $me = $this->identity($auth->personalIdentityId);
        if ($me['KycStatus'] !== 'VERIFIED') {
            throw ApiException::forbidden('KYC verification is required before paying a contribution.');
        }
        if (empty($me['Email'])) {
            throw new ApiException(422, 'BUSINESS_RULE_VIOLATION', 'An email address is required for card and transfer payments. Add one to your profile first.',
                ['Email' => ['The payment providers send the receipt to this address.']]);
        }
        if ($v['ReferralCode'] !== null) {
            // Domain Rules §4.1: an invalid code is rejected BEFORE the member pays (400 / own code 422).
            $this->boards->assertReferralCodeUsable($auth->personalIdentityId, $v['ReferralCode']);
        }

        $quote = $this->quotes->contributionQuote();
        $now = $this->clock->now();
        $expires = $now->modify('+' . $this->quotes->intentTtlMinutes() . ' minutes');
        $uuid = Random::uuid();
        $reference = 'DA-' . strtoupper(str_replace('-', '', Random::uuid()));
        $meta = ['ReferralCode' => $v['ReferralCode'], 'FeeAbsorbed' => $quote['FeeAbsorbed'], 'FeeBreakdown' => $quote['FeeBreakdown']];

        $this->pdo->beginTransaction();
        try {
            $id = $this->intents->insert([
                'Uuid' => $uuid, 'PersonalIdentityId' => $auth->personalIdentityId, 'Purpose' => self::PURPOSE,
                'Provider' => $adapter->getName(), 'Method' => $v['Method'], 'Amount' => $quote['BaseAmount'],
                'FeeAmount' => $quote['FeeAmount'], 'TotalAmount' => $quote['TotalAmount'], 'Currency' => $quote['Currency'],
                'Status' => 'PENDING', 'ProviderReference' => $reference, 'IdempotencyKey' => $v['IdempotencyKey'],
                'MetadataJson' => json_encode($meta, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                'ExpiresAt' => DbTime::format($expires), 'CreatedAt' => DbTime::format($now), 'UpdatedAt' => DbTime::format($now),
            ]);
            $this->audit->log('MEMBER', $auth->personalIdentityId, 'PAYMENT_INITIATED', 'payment_intent', $id, null, [
                'Provider' => $adapter->getName(), 'Method' => $v['Method'], 'ProviderReference' => $reference,
                'BaseAmount' => $quote['BaseAmount'], 'FeeAmount' => $quote['FeeAmount'], 'TotalAmount' => $quote['TotalAmount'],
                'ExpiresAt' => DbTime::format($expires), 'ReferralCode' => $v['ReferralCode'],
            ], $ip, $ua);
            $this->pdo->commit();
        } catch (PDOException $e) {
            $this->pdo->rollBack();
            // Concurrent request with the same key won the unique index (uq_pin_idem): replay it.
            $again = $this->intents->findByIdempotencyKey($auth->personalIdentityId, $v['IdempotencyKey']);
            if ($again !== null) {
                return $this->replayInitiate($again, $v);
            }
            throw $e;
        }

        // The provider call happens OUTSIDE the transaction: a slow provider never holds row locks.
        try {
            $session = $adapter->initiate(new PaymentIntent($uuid, $reference, self::PURPOSE, $v['Method'], $quote['BaseAmount'],
                $quote['FeeAmount'], $quote['TotalAmount'], $quote['Currency'], (string) $me['Email'], (string) $me['Phone'],
                (string) $me['FullName'], $expires, $this->callbackUrl));
        } catch (PaymentProviderException $e) {
            $failedAt = DbTime::format($this->clock->now());
            $this->intents->update($id, ['Status' => 'FAILED', 'FailureReason' => mb_substr('PROVIDER_ERROR: ' . $e->getMessage(), 0, 255),
                'CompletedAt' => $failedAt], $failedAt);
            $this->audit->log('SYSTEM', null, 'PAYMENT_FAILED', 'payment_intent', $id, ['Status' => 'PENDING'],
                ['Status' => 'FAILED', 'Reason' => 'PROVIDER_ERROR', 'Provider' => $adapter->getName()], $ip, $ua);
            throw new ApiException(503, 'SERVICE_UNAVAILABLE', 'The payment provider is not available right now. Please try again with a new IdempotencyKey.');
        }
        $this->intents->update($id, ['CheckoutUrl' => $session->checkoutUrl], DbTime::format($this->clock->now()));
        return ['status' => 201, 'data' => $this->view($this->intents->find($id)), 'replayed' => false];
    }

    // =============================================================== reads

    /** GET /payments/intents/{uuid} — own intents only (another member's → 404). @return array<string,mixed> */
    public function show(AuthContext $auth, string $uuid): array
    {
        $intent = $this->owned($auth, $uuid);
        $this->expireIfDue((int) $intent['Id']);
        return $this->view($this->intents->find((int) $intent['Id']));
    }

    // ============================================================== verify

    /** POST /payments/intents/{uuid}/verify — asks the provider, then settles. @return array<string,mixed> */
    public function verify(AuthContext $auth, string $uuid, ?string $ip, ?string $ua): array
    {
        $intent = $this->owned($auth, $uuid);
        $this->expireIfDue((int) $intent['Id']);
        $intent = $this->intents->find((int) $intent['Id']);
        if (in_array($intent['Status'], ['PENDING', 'EXPIRED'], true) && !self::flagged($intent)) {
            $adapter = $this->adapters->get((string) $intent['Provider'])
                ?? throw new ApiException(503, 'SERVICE_UNAVAILABLE', 'This payment provider is not enabled.');
            try {
                $result = $adapter->verify((string) $intent['ProviderReference']);
            } catch (PaymentProviderException) {
                throw new ApiException(503, 'SERVICE_UNAVAILABLE', 'The payment provider is not available right now. Please try again shortly.');
            }
            $this->settle((int) $intent['Id'], $result, 'VERIFY', 'MEMBER', $auth->personalIdentityId, $ip, $ua);
        }
        return $this->view($this->intents->find((int) $intent['Id']));
    }

    // ============================================================= webhook

    /**
     * POST /webhooks/payin/{provider}. Public route; the provider signature is the authentication.
     * @param array<string,mixed> $payload
     * @param array<string,list<string>> $headers
     * @return array<string,mixed>
     */
    public function webhook(string $provider, array $payload, array $headers, string $rawBody, ?string $ip, ?string $ua): array
    {
        $adapter = $this->adapters->get($provider) ?? throw ApiException::notFound('Unknown payment provider.');
        try {
            $outcome = $adapter->handleWebhook($payload, $headers, $rawBody);
        } catch (InvalidWebhookSignature) {
            $this->audit->log('SYSTEM', null, 'PAYMENT_WEBHOOK_REJECTED', 'payment_intent', null, null,
                ['Provider' => $adapter->getName(), 'Reason' => 'INVALID_SIGNATURE'], $ip, $ua);
            throw ApiException::unauthenticated('Invalid webhook signature.');
        } catch (PaymentProviderException) {
            // e.g. Flutterwave re-verification failed: 503 makes the provider retry later.
            throw new ApiException(503, 'SERVICE_UNAVAILABLE', 'Verification with the provider failed; please retry.');
        }
        if ($outcome->result === null) {
            return ['Received' => true, 'Processed' => false, 'Event' => $outcome->event];
        }
        $intent = $this->intents->findByProviderReference($adapter->getName(), $outcome->result->providerReference);
        if ($intent === null) {
            return ['Received' => true, 'Processed' => false, 'Event' => $outcome->event];
        }
        $status = $this->settle((int) $intent['Id'], $outcome->result, 'WEBHOOK', 'SYSTEM', null, $ip, $ua);
        return ['Received' => true, 'Processed' => true, 'Event' => $outcome->event, 'Status' => $status];
    }

    // ============================================================== settle

    /**
     * Applies the provider's answer to one intent. Safe to call any number of times for the same payment.
     * @return string the intent's Status afterwards
     */
    public function settle(int $intentId, PaymentResult $result, string $source, string $actorType, ?int $actorId,
                           ?string $ip = null, ?string $ua = null): string
    {
        if ($result->status === PaymentResult::PENDING) {
            return (string) $this->intents->find($intentId)['Status'];
        }
        // Lock order as in BoardContributionService::create: placement lock FIRST, then row locks.
        $locked = $this->bcs->acquirePlacementLock();
        if (!$locked) {
            throw new ApiException(503, 'SERVICE_UNAVAILABLE', 'Placement is busy. Please retry.');
        }
        $progressBcId = null;
        $this->pdo->beginTransaction();
        try {
            $nowDt = $this->clock->now();
            $now = DbTime::format($nowDt);
            $intent = $this->intents->find($intentId, true);
            $status = (string) $intent['Status'];

            if ($status === 'SUCCESS' || !in_array($status, ['PENDING', 'EXPIRED'], true) || self::flagged($intent)) {
                // Duplicate webhook / verify, or a payment already refused: nothing changes, nothing is credited twice.
                $this->pdo->commit();
                return $status;
            }

            if ($result->status === PaymentResult::FAILED) {
                if ($status === 'PENDING') {
                    $this->intents->update($intentId, ['Status' => 'FAILED', 'CompletedAt' => $now,
                        'FailureReason' => mb_substr('PROVIDER: ' . ($result->message ?? 'failed'), 0, 255)], $now);
                    $this->audit->log($actorType, $actorId, 'PAYMENT_FAILED', 'payment_intent', $intentId, ['Status' => 'PENDING'],
                        ['Status' => 'FAILED', 'Source' => $source, 'Provider' => $intent['Provider']], $ip, $ua);
                    $this->notifyMember($intent, 'payment.failed', 'Your contribution payment did not go through',
                        ['Reason' => 'The payment provider reported that the payment failed.'], 'Contribution payment failed.');
                    $status = 'FAILED';
                }
                $this->pdo->commit();
                return $status;
            }

            // ---- SUCCESS reported. Check it really pays THIS intent.
            $expected = (string) $intent['TotalAmount'];
            if ($result->amount === null || Money::toMinor($result->amount) !== Money::toMinor($expected)
                || strtoupper((string) $result->currency) !== $intent['Currency']) {
                $this->refuse($intent, 'FAILED', 'AMOUNT_MISMATCH', 'PAYMENT_AMOUNT_MISMATCH', [
                    'Expected' => $expected . ' ' . $intent['Currency'],
                    'Collected' => ($result->amount ?? 'unknown') . ' ' . ($result->currency ?? ''),
                ], $source, $actorType, $actorId, $now, $ip, $ua);
                $this->pdo->commit();
                return 'FAILED';
            }
            $expiresAt = DbTime::parse((string) $intent['ExpiresAt']);
            $paidAt = $result->paidAt ?? $nowDt;
            if ($paidAt > $expiresAt) {
                $this->refuse($intent, 'EXPIRED', 'PAID_AFTER_EXPIRY', 'PAYMENT_RECEIVED_AFTER_EXPIRY', [
                    'PaidAt' => $paidAt->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM), 'ExpiresAt' => DbTime::iso((string) $intent['ExpiresAt']),
                ], $source, $actorType, $actorId, $now, $ip, $ua);
                $this->pdo->commit();
                return 'EXPIRED';
            }

            // ---- Paid. Intent SUCCESS + ledger + audit + payment.received.
            $identityId = (int) $intent['PersonalIdentityId'];
            $this->pdo->prepare('SELECT Id FROM personal_identity WHERE Id = ? FOR UPDATE')->execute([$identityId]);
            $this->intents->update($intentId, ['Status' => 'SUCCESS', 'CompletedAt' => $now, 'FailureReason' => null], $now);
            $fee = (string) $intent['FeeAmount'];
            $this->ledger->post('PERSONAL_IDENTITY', $identityId, 'CREDIT', $expected, $fee, (string) $intent['Amount'],
                'CONTRIBUTION_PAYIN', 'PAYMENT_INTENT', $intentId, "Contribution pay-in via {$intent['Provider']} ({$intent['ProviderReference']})", $now);
            if (Money::toMinor($fee) > 0) {
                $this->ledger->post('PERSONAL_IDENTITY', $identityId, 'DEBIT', $fee, '0.00', $fee,
                    'FEE', 'PAYMENT_INTENT', $intentId, 'Contribution processing fee', $now);
            }
            $this->audit->log($actorType, $actorId, 'PAYMENT_SUCCEEDED', 'payment_intent', $intentId, ['Status' => $status], [
                'Status' => 'SUCCESS', 'Source' => $source, 'Provider' => $intent['Provider'], 'ProviderReference' => $intent['ProviderReference'],
                'TotalAmount' => $expected, 'FeeAmount' => $fee, 'Channel' => $result->channel,
            ], $ip, $ua);
            $this->notifyMember($intent, 'payment.received', 'We received your contribution payment', [
                'Reference' => (string) $intent['ProviderReference'],
                'Provider' => ucfirst((string) $intent['Provider']),
            ], 'Contribution payment received.');

            // ---- Board Contribution + placement (Domain Rules §3 step 5). Savepoint: a BC problem never undoes the payment.
            $this->pdo->exec('SAVEPOINT bc_create');
            try {
                $paid = PaymentIntentGate::paid($this->intents->find($intentId));
                $made = $this->boards->createForPayment($identityId, self::meta($intent)['ReferralCode'] ?? null, $paid, $now, $ip, $ua);
                $this->gate->consumed($paid, $made['bcId'], $now);
                $this->pdo->exec('RELEASE SAVEPOINT bc_create');
                if ($made['placement']->placementParentBcId !== null) {
                    $progressBcId = $made['bcId'];
                }
            } catch (ApiException $e) {
                $this->pdo->exec('ROLLBACK TO SAVEPOINT bc_create');
                $meta = self::meta($intent);
                $meta['BcDeferredReason'] = $e->getMessage();
                $this->intents->update($intentId, ['MetadataJson' => json_encode($meta, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)], $now);
                $this->audit->log('SYSTEM', null, 'PAYMENT_BC_DEFERRED', 'payment_intent', $intentId, null,
                    ['Reason' => $e->getMessage(), 'ErrorCode' => $e->errorCode], $ip, $ua);
            }

            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        } finally {
            $this->bcs->releasePlacementLock();
        }

        // Phase 4: progression runs after commit, exactly as after POST /board-contributions.
        if ($progressBcId !== null && $this->queue !== null) {
            $this->queue->push(new BoardProgressionJob($progressBcId));
        }
        return 'SUCCESS';
    }

    // ============================================================== expiry

    /** Expiry sweep (`composer payments:expire`). @return int intents expired */
    public function expirePending(): int
    {
        $n = 0;
        foreach ($this->intents->expiredPendingIds(DbTime::format($this->clock->now())) as $id) {
            $n += $this->expireIfDue($id) ? 1 : 0;
        }
        return $n;
    }

    /** PENDING past ExpiresAt -> EXPIRED. A provider SUCCESS paid before ExpiresAt can still settle it later. */
    private function expireIfDue(int $intentId): bool
    {
        $this->pdo->beginTransaction();
        try {
            $now = DbTime::format($this->clock->now());
            $i = $this->intents->find($intentId, true);
            if ($i === null || $i['Status'] !== 'PENDING' || (string) $i['ExpiresAt'] >= $now) {
                $this->pdo->commit();
                return false;
            }
            $this->intents->update($intentId, ['Status' => 'EXPIRED', 'CompletedAt' => $now], $now);
            $this->audit->log('SYSTEM', null, 'PAYMENT_EXPIRED', 'payment_intent', $intentId, ['Status' => 'PENDING'],
                ['Status' => 'EXPIRED', 'ExpiresAt' => $i['ExpiresAt']]);
            $this->pdo->commit();
            return true;
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    // ============================================================= helpers

    /** @param array<string,mixed> $intent @param array<string,mixed> $details */
    private function refuse(array $intent, string $newStatus, string $reason, string $action, array $details, string $source,
                            string $actorType, ?int $actorId, string $now, ?string $ip, ?string $ua): void
    {
        $meta = self::meta($intent);
        $meta['NeedsReview'] = true;   // money was collected but not accepted: Treasurer review / refund
        $meta['ReviewReason'] = $reason;
        $this->intents->update((int) $intent['Id'], ['Status' => $newStatus, 'FailureReason' => $reason,
            'CompletedAt' => $intent['CompletedAt'] ?? $now,
            'MetadataJson' => json_encode($meta, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)], $now);
        $this->audit->log($actorType, $actorId, $action, 'payment_intent', (int) $intent['Id'], ['Status' => $intent['Status']],
            ['Status' => $newStatus, 'Reason' => $reason, 'Source' => $source] + $details, $ip, $ua);
    }

    /** @param array<string,mixed> $intent */
    private static function flagged(array $intent): bool
    {
        return !empty(self::meta($intent)['NeedsReview']);
    }

    /** @param array<string,mixed> $intent @return array<string,mixed> */
    private static function meta(array $intent): array
    {
        $m = $intent['MetadataJson'] === null ? [] : json_decode((string) $intent['MetadataJson'], true);
        return is_array($m) ? $m : [];
    }

    /** @param array<string,mixed> $intent @param array<string,mixed> $extra */
    private function notifyMember(array $intent, string $template, string $subject, array $extra, string $summary): void
    {
        $me = $this->identity((int) $intent['PersonalIdentityId']);
        if (empty($me['Email'])) {
            return;
        }
        $this->notifier->queue((int) $me['Id'], new NotificationMessage(
            channel: 'email',
            to: (string) $me['Email'],
            templateKey: $template,
            templateData: ['FullName' => $me['FullName'], 'Amount' => '₦' . number_format((float) $intent['TotalAmount'], 2),
                'Subject' => $subject] + $extra,
            subject: $subject,
            meta: ['payment_intent_id' => (int) $intent['Id']],
        ), $summary);
    }

    /** @return array<string,mixed> */
    private function identity(int $id): array
    {
        $q = $this->pdo->prepare('SELECT Id, FullName, Email, Phone, KycStatus FROM personal_identity WHERE Id = ? AND DeletedAt IS NULL');
        $q->execute([$id]);
        return $q->fetch() ?: throw ApiException::unauthenticated();
    }

    /** @return array<string,mixed> */
    private function owned(AuthContext $auth, string $uuid): array
    {
        $i = preg_match('/^[0-9a-fA-F-]{36}$/', $uuid) ? $this->intents->findByUuid($uuid) : null;
        if ($i === null || (int) $i['PersonalIdentityId'] !== $auth->personalIdentityId) {
            throw ApiException::notFound('Payment intent not found.');
        }
        return $i;
    }

    /**
     * @param array<string,mixed> $in
     * @return array{Provider:string,Method:string,IdempotencyKey:string,ReferralCode:?string}
     */
    private function validateInitiate(array $in, string $headerKey): array
    {
        $errors = [];
        $provider = $in['Provider'] ?? null;
        $adapter = is_string($provider) ? $this->adapters->get($provider) : null;
        if ($adapter === null) {
            $errors['Provider'] = ['The Provider must be one of: ' . (implode(', ', $this->adapters->names()) ?: '(none enabled)') . '.'];
        }
        $method = $in['Method'] ?? null;
        if ($method !== null && !is_string($method)) {
            $errors['Method'] = ['The Method must be a string.'];
            $method = null;
        }
        $method = $method === null || $method === '' ? null : strtolower($method);
        if ($adapter !== null) {
            $method ??= $adapter->supportsMethods()[0];
            if (!in_array($method, $adapter->supportsMethods(), true)) {
                $errors['Method'] = ['The Method must be one of: ' . implode(', ', $adapter->supportsMethods()) . '.'];
            }
        }
        $key = $in['IdempotencyKey'] ?? ($headerKey !== '' ? $headerKey : null);
        $key = is_string($key) ? strtolower(trim($key)) : '';
        if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $key)) {
            $errors['IdempotencyKey'] = ['The IdempotencyKey is required and must be a UUID.'];
        }
        $code = $in['ReferralCode'] ?? null;
        if ($code !== null && !is_string($code)) {
            $errors['ReferralCode'] = ['The ReferralCode must be a string.'];
            $code = null;
        }
        $code = $code === null || trim($code) === '' ? null : mb_substr(ReferralCodeGenerator::normalise($code), 0, 100);
        if ($errors !== []) {
            throw ApiException::validation($errors);
        }
        return ['Provider' => $adapter->getName(), 'Method' => (string) $method, 'IdempotencyKey' => $key, 'ReferralCode' => $code];
    }

    /**
     * Same key + same request -> the same intent (200, Idempotent-Replayed); same key + different request -> 409.
     * @param array<string,mixed> $existing
     * @param array{Provider:string,Method:string,IdempotencyKey:string,ReferralCode:?string} $v
     * @return array{status:int,data:array<string,mixed>,replayed:bool}
     */
    private function replayInitiate(array $existing, array $v): array
    {
        $same = $existing['Provider'] === $v['Provider'] && $existing['Method'] === $v['Method']
            && (self::meta($existing)['ReferralCode'] ?? null) === $v['ReferralCode'];
        if (!$same) {
            throw ApiException::conflict(['IdempotencyKey' => ['This IdempotencyKey was already used with a different request.']],
                'Idempotency-Key already used.');
        }
        return ['status' => 200, 'data' => $this->view($existing), 'replayed' => true];
    }

    /** @param array<string,mixed> $q @return array<string,mixed> */
    private static function quoteView(array $q): array
    {
        return [
            'BaseAmount' => (float) $q['BaseAmount'],
            'FeeAmount' => (float) $q['FeeAmount'],
            'TotalAmount' => (float) $q['TotalAmount'],
            'Currency' => $q['Currency'],
            'FeeAbsorbed' => (bool) $q['FeeAbsorbed'],
            'FeeBreakdown' => array_map(fn(array $f) => ['Code' => $f['Code'], 'Label' => $f['Label'],
                'Rate' => $f['Rate'] === null ? null : (float) $f['Rate'], 'Amount' => (float) $f['Amount'], 'BorneBy' => $f['BorneBy']],
                $q['FeeBreakdown']),
        ];
    }

    /** @param array<string,mixed> $i @return array<string,mixed> */
    private function view(array $i): array
    {
        $meta = self::meta($i);
        $bc = $i['BoardContributionId'] === null ? null : $this->bcs->summary((int) $i['BoardContributionId']);
        return [
            'PaymentIntentUuid' => $i['Uuid'],
            'Purpose' => $i['Purpose'],
            'Status' => $i['Status'],
            'Provider' => $i['Provider'],
            'Method' => $i['Method'],
            'BaseAmount' => (float) $i['Amount'],
            'FeeAmount' => (float) $i['FeeAmount'],
            'TotalAmount' => (float) $i['TotalAmount'],
            'Currency' => $i['Currency'],
            'FeeBreakdown' => self::quoteView(['BaseAmount' => $i['Amount'], 'FeeAmount' => $i['FeeAmount'], 'TotalAmount' => $i['TotalAmount'],
                'Currency' => $i['Currency'], 'FeeAbsorbed' => $meta['FeeAbsorbed'] ?? false, 'FeeBreakdown' => $meta['FeeBreakdown'] ?? []])['FeeBreakdown'],
            'ProviderReference' => $i['ProviderReference'],
            'CheckoutUrl' => $i['Status'] === 'PENDING' ? $i['CheckoutUrl'] : null,
            'ReferralCode' => $meta['ReferralCode'] ?? null,
            'ExpiresAt' => DbTime::iso((string) $i['ExpiresAt']),
            'CompletedAt' => DbTime::iso($i['CompletedAt']),
            'FailureReason' => $i['FailureReason'],
            'BoardContributionUuid' => $bc['Uuid'] ?? null,
            'BoardContributionPending' => $i['Status'] === 'SUCCESS' && $bc === null,
            'CreatedAt' => DbTime::iso((string) $i['CreatedAt']),
        ];
    }
}
