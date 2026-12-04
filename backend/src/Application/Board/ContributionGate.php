<?php
declare(strict_types=1);

namespace Adashe\Application\Board;

use Adashe\Http\Exception\ApiException;

/**
 * Contribution payment gate (Domain Rules §2, §8.1 ContributionGate.assertPaid; Payments PRD §1
 * "Only after successful payment is Board Contribution activated / placed").
 *
 * BoardContributionService calls assertPaid() inside the create transaction, BEFORE the BC row is
 * written or placed. If it throws, nothing is written: no BC, no payment row, no placement.
 * After the BC row exists (same transaction) it calls consumed(), so the gate can mark the payment
 * as used: one payment funds exactly one Board Contribution.
 *
 * Implementations:
 *  - PaymentIntentGate   production (Phase 3B): a payment_intent in SUCCESS, not yet linked to a BC.
 *  - DeclaredPaymentGate the Phase 3 stub (the member's own CASH / BANK_TRANSFER claim). Only allowed
 *                        with APP_ENV local/testing and PAYMENT_GATE=DECLARED.
 *  - tests/Support/MarkPaidContributionGate  the markPaid() test helper.
 */
interface ContributionGate
{
    /**
     * Returns only when the member has a SUCCESS contribution payment that has not funded a BC yet.
     *
     * @throws ApiException 422 BUSINESS_RULE_VIOLATION when the payment has not succeeded,
     *                      409 CONFLICT when the payment evidence already funded another BC.
     */
    public function assertPaid(int $personalIdentityId, ?string $paymentMethod, ?string $paymentReference,
                               ?string $paymentIntentUuid = null): PaidContribution;

    /** The BC funded by $paid now exists (same transaction). */
    public function consumed(PaidContribution $paid, int $boardContributionId, string $now): void;

    /** Shared rejection, so every gate fails the same way. */
    public const NOT_PAID_MESSAGE = 'The contribution payment has not succeeded. A Board Contribution is only activated and placed after payment SUCCESS.';
}
