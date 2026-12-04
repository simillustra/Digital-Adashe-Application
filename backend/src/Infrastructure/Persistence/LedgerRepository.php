<?php
declare(strict_types=1);

namespace Adashe\Infrastructure\Persistence;

use Adashe\Domain\Payment\Money;
use Adashe\Infrastructure\Security\Random;
use PDO;

/**
 * ledger_entry (Payments PRD §6.5): every pay-in, fee and contribution settlement. Amounts are positive,
 * Direction gives the sign; BalanceAfter is the owner's running ledger balance (CREDIT +, DEBIT −).
 *
 * The caller must hold a lock that serialises the owner's entries (PaymentService locks the
 * personal_identity row) so BalanceAfter cannot race. uq_le_reference refuses a second entry of the
 * same TxnType for the same reference: the database itself prevents a double credit.
 */
final class LedgerRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function balance(string $ownerType, ?int $ownerId): string
    {
        $q = $this->pdo->prepare('SELECT BalanceAfter FROM ledger_entry WHERE OwnerType = ? AND OwnerId <=> ? ORDER BY Id DESC LIMIT 1');
        $q->execute([$ownerType, $ownerId]);
        $v = $q->fetchColumn();
        return $v === false ? '0.00' : (string) $v;
    }

    public function post(string $ownerType, ?int $ownerId, string $direction, string $amount, string $feeAmount, string $netAmount,
                         string $txnType, string $referenceType, int $referenceId, string $narration, string $now, string $currency = 'NGN'): int
    {
        $delta = Money::toMinor($amount) * ($direction === 'CREDIT' ? 1 : -1);
        $after = Money::fromMinor(Money::toMinor($this->balance($ownerType, $ownerId)) + $delta);
        $this->pdo->prepare('INSERT INTO ledger_entry (Uuid, OwnerType, OwnerId, Direction, Amount, FeeAmount, NetAmount, Currency, TxnType,
                ReferenceType, ReferenceId, Narration, BalanceAfter, CreatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([Random::uuid(), $ownerType, $ownerId, $direction, $amount, $feeAmount, $netAmount, $currency, $txnType,
                $referenceType, $referenceId, mb_substr($narration, 0, 255), $after, $now]);
        return (int) $this->pdo->lastInsertId();
    }

    /** @return list<array<string,mixed>> */
    public function forReference(string $referenceType, int $referenceId): array
    {
        $q = $this->pdo->prepare('SELECT * FROM ledger_entry WHERE ReferenceType = ? AND ReferenceId = ? ORDER BY Id');
        $q->execute([$referenceType, $referenceId]);
        return $q->fetchAll();
    }
}
