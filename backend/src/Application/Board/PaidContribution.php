<?php
declare(strict_types=1);

namespace Adashe\Application\Board;

/**
 * Evidence that one contribution has been paid, returned by ContributionGate::assertPaid and written to
 * contribution_payment. $paymentIntentId is set when the money came through the Pay-In gate (Phase 3B).
 */
final class PaidContribution
{
    public function __construct(
        public readonly string $paymentMethod,        // contribution_payment.PaymentMethod: CASH | BANK_TRANSFER | CARD | USSD
        public readonly ?string $paymentReference,
        public readonly ?int $paymentIntentId = null,
    ) {
    }
}
