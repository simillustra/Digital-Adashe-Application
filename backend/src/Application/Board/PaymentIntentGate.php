<?php
declare(strict_types=1);

namespace Adashe\Application\Board;

use Adashe\Http\Exception\ApiException;
use Adashe\Infrastructure\Persistence\LedgerRepository;
use Adashe\Infrastructure\Persistence\PaymentIntentRepository;

/**
 * The production contribution gate (Phase 3B; replaces DeclaredPaymentGate, closes PHASE3_NOTES Q15).
 * A Board Contribution can only be created from a payment_intent that the PROVIDER confirmed (webhook with a
 * valid signature, or a server-side verify call), Status = SUCCESS, and that has not funded a BC yet.
 * The member's own PaymentMethod / PaymentReference are ignored: they are not evidence.
 *
 * consumed() links the intent to the BC (uq_pin_bc + "WHERE BoardContributionId IS NULL") and writes the
 * CONTRIBUTION_SETTLEMENT ledger debit (uq_le_reference), so one payment can fund one BC only.
 */
final class PaymentIntentGate implements ContributionGate
{
    public const METHOD_TO_PAYMENT_METHOD = ['card' => 'CARD', 'bank_transfer' => 'BANK_TRANSFER', 'ussd' => 'USSD'];

    public function __construct(
        private readonly PaymentIntentRepository $intents,
        private readonly LedgerRepository $ledger,
    ) {
    }

    public function assertPaid(int $personalIdentityId, ?string $paymentMethod, ?string $paymentReference,
                               ?string $paymentIntentUuid = null): PaidContribution
    {
        $intent = $paymentIntentUuid !== null
            ? $this->intents->findByUuid($paymentIntentUuid, true)
            : $this->intents->oldestUnconsumedSuccessForUpdate($personalIdentityId);
        if ($intent === null || (int) $intent['PersonalIdentityId'] !== $personalIdentityId
            || $intent['Purpose'] !== 'CONTRIBUTION' || $intent['Status'] !== 'SUCCESS' || $intent['BoardContributionId'] !== null) {
            throw new ApiException(422, 'BUSINESS_RULE_VIOLATION', self::NOT_PAID_MESSAGE, [
                'Payment' => ['Pay the contribution first: POST /api/v1/payments/contribution/initiate.'],
            ]);
        }
        return self::paid($intent);
    }

    public function consumed(PaidContribution $paid, int $boardContributionId, string $now): void
    {
        if ($paid->paymentIntentId === null) {
            return;
        }
        if (!$this->intents->linkBoardContribution($paid->paymentIntentId, $boardContributionId, $now)) {
            throw ApiException::conflict(['Payment' => ['This payment has already funded a Board Contribution.']],
                'This payment has already funded a Board Contribution.');
        }
        $intent = $this->intents->find($paid->paymentIntentId);
        $this->ledger->post('PERSONAL_IDENTITY', (int) $intent['PersonalIdentityId'], 'DEBIT', (string) $intent['Amount'], '0.00',
            (string) $intent['Amount'], 'CONTRIBUTION_SETTLEMENT', 'PAYMENT_INTENT', (int) $intent['Id'],
            "Contribution applied to Board Contribution #$boardContributionId", $now);
    }

    /** @param array<string,mixed> $intent */
    public static function paid(array $intent): PaidContribution
    {
        return new PaidContribution(self::METHOD_TO_PAYMENT_METHOD[$intent['Method']] ?? 'CARD',
            (string) $intent['ProviderReference'], (int) $intent['Id']);
    }
}
