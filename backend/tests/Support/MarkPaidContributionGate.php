<?php
declare(strict_types=1);

namespace Adashe\Tests\Support;

use Adashe\Application\Board\ContributionGate;
use Adashe\Application\Board\PaidContribution;
use Adashe\Http\Exception\ApiException;

/**
 * Test stand-in for the Pay-In payment service (AI_PROMPTS/PHASE_03 updated, deliverable 4:
 * "Integration test helper markPaid()"). A member has no SUCCESS payment until markPaid() is called;
 * each successful create consumes one paid contribution. The real gate is PaymentIntentGate (Phase 3B).
 */
final class MarkPaidContributionGate implements ContributionGate
{
    /** @var array<int,int> personal identity id => paid contributions not yet used */
    private array $paid = [];

    public function markPaid(int $personalIdentityId, int $contributions = 1): void
    {
        $this->paid[$personalIdentityId] = ($this->paid[$personalIdentityId] ?? 0) + $contributions;
    }

    public function assertPaid(int $personalIdentityId, ?string $paymentMethod, ?string $paymentReference,
                               ?string $paymentIntentUuid = null): PaidContribution
    {
        if (($this->paid[$personalIdentityId] ?? 0) < 1) {
            throw new ApiException(422, 'BUSINESS_RULE_VIOLATION', self::NOT_PAID_MESSAGE);
        }
        $this->paid[$personalIdentityId]--;
        return new PaidContribution($paymentMethod ?? 'CASH', $paymentReference);
    }

    public function consumed(PaidContribution $paid, int $boardContributionId, string $now): void
    {
    }
}
