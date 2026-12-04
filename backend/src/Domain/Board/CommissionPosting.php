<?php
declare(strict_types=1);

namespace Adashe\Domain\Board;

/**
 * One referral commission and who received it (Domain Rules §6, §8.1 CommissionService.onLevelAdvance → CommissionPostings[]).
 * Mirrors a commission_posting row.
 *
 *   DIRECT   the BC that advanced had referred someone (HasReferred = 1) and was eligible: it gets the bonus
 *   UPLINE   it was not eligible; the next eligible BC up its referral line gets it (REFERRAL_BONUS_FALLBACK)
 *   SURPLUS  it was not eligible and the policy (or the lack of an eligible upline) sends it to the
 *            cooperative surplus / risk fund (risk_fund_ledger INFLOW SURPLUS_ALLOCATION)
 */
final class CommissionPosting
{
    public const DIRECT = 'DIRECT';
    public const UPLINE = 'UPLINE';
    public const SURPLUS = 'SURPLUS';

    public function __construct(
        public readonly int $id,
        public readonly int $sourceBcId,
        public readonly string $level,
        public readonly string $amount,             // DECIMAL string, always "1250.00"
        public readonly string $status,             // PENDING_FALLBACK | POSTED
        public readonly ?string $outcome,           // DIRECT | UPLINE | SURPLUS (null while pending)
        public readonly ?string $ineligibleReason,
        public readonly ?string $policyApplied,
        public readonly ?int $beneficiaryBcId,
        public readonly ?int $payoutLedgerId,
        public readonly ?int $riskFundLedgerId,
    ) {
    }

    /** @param array<string,mixed> $r commission_posting row */
    public static function fromRow(array $r): self
    {
        $int = static fn(mixed $v): ?int => $v === null ? null : (int) $v;
        return new self((int) $r['Id'], (int) $r['SourceBcId'], (string) $r['Level'], (string) $r['Amount'], (string) $r['Status'],
            $r['Outcome'], $r['IneligibleReason'], $r['PolicyApplied'], $int($r['BeneficiaryBcId']),
            $int($r['PayoutLedgerId']), $int($r['RiskFundLedgerId']));
    }
}
