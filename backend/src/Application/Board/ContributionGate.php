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
 */
interface ContributionGate
{
    /**
     * Returns only when the member's initial contribution payment is SUCCESS.
     *
     * @throws ApiException 422 BUSINESS_RULE_VIOLATION when the payment has not succeeded,
     *                      409 CONFLICT when the payment evidence already funded another BC.
     */
    public function assertPaid(int $personalIdentityId, string $paymentMethod, ?string $paymentReference): void;

    /** Shared rejection, so every gate fails the same way. */
    public const NOT_PAID_MESSAGE = 'The contribution payment has not succeeded. A Board Contribution is only activated and placed after payment SUCCESS.';
}
