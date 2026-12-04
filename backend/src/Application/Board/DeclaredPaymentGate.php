<?php
declare(strict_types=1);

namespace Adashe\Application\Board;

use Adashe\Http\Exception\ApiException;
use Adashe\Infrastructure\Persistence\BoardContributionRepository;

/**
 * The production gate until the Pay-In phase (AI_PROMPTS/PHASE_03B) ships its payment service.
 *
 * It accepts the member's declared CASH / BANK_TRANSFER payment, which is what the Schema PRD's
 * sp_CreateBoardContribution does (payment CONFIRMED at once). It still refuses a bank reference that
 * already funded another contribution (PHASE3_NOTES D3).
 *
 * This is NOT a verified payment: see PHASE3_NOTES Q15. Phase 3B replaces this class with a gate that
 * asks the payment service for a payment_intent in SUCCESS. Nothing else in the create flow changes,
 * because BoardContributionService only depends on the ContributionGate interface.
 */
final class DeclaredPaymentGate implements ContributionGate
{
    public function __construct(private readonly BoardContributionRepository $bcs)
    {
    }

    public function assertPaid(int $personalIdentityId, string $paymentMethod, ?string $paymentReference): void
    {
        if ($paymentMethod === 'BANK_TRANSFER' && $this->bcs->bankReferenceAlreadyUsed((string) $paymentReference)) {
            throw ApiException::conflict(['PaymentReference' => ['This payment reference has already been used.']],
                'This payment reference has already been used.');
        }
    }
}
