<?php
declare(strict_types=1);

namespace Adashe\Application\Board;

use Adashe\Http\Exception\ApiException;
use Adashe\Infrastructure\Persistence\BoardContributionRepository;

/**
 * The Phase 3 stub gate: it accepts the member's declared CASH / BANK_TRANSFER payment, which is what the
 * Schema PRD's sp_CreateBoardContribution does (payment CONFIRMED at once). It still refuses a bank
 * reference that already funded another contribution (PHASE3_NOTES D3).
 *
 * This is NOT a verified payment (PHASE3_NOTES Q15). Since Phase 3B the production gate is
 * PaymentIntentGate; this one is only built when PAYMENT_GATE=DECLARED and APP_ENV is local/testing
 * (Application refuses it elsewhere, and check:production fails on it). The test suite uses it for the
 * Phase 3–9 tests whose subject is not payment.
 */
final class DeclaredPaymentGate implements ContributionGate
{
    public function __construct(private readonly BoardContributionRepository $bcs)
    {
    }

    public function assertPaid(int $personalIdentityId, ?string $paymentMethod, ?string $paymentReference,
                               ?string $paymentIntentUuid = null): PaidContribution
    {
        if ($paymentMethod === null) {
            throw ApiException::validation(['PaymentMethod' => ['The PaymentMethod must be one of: CASH, BANK_TRANSFER.']]);
        }
        if ($paymentMethod === 'BANK_TRANSFER' && $this->bcs->bankReferenceAlreadyUsed((string) $paymentReference)) {
            throw ApiException::conflict(['PaymentReference' => ['This payment reference has already been used.']],
                'This payment reference has already been used.');
        }
        return new PaidContribution($paymentMethod, $paymentReference);
    }

    public function consumed(PaidContribution $paid, int $boardContributionId, string $now): void
    {
    }
}
