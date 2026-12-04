<?php
declare(strict_types=1);

namespace Adashe\Domain\Board;

/**
 * Who a new Board Contribution is placed under (Domain Rules §4, §8.1 ReferralService.resolveSponsor).
 *
 *   REFERRAL     a valid ReferralCode was used: the sponsor IS the referrer. ReferredByBcId = sponsor,
 *                so the sponsor gets HasReferred = 1 and a referral_event (Domain Rules §6).
 *   AUTO_ASSIGN  no code: the backend picked the entry node of the active tree (§4.2). Not a referral:
 *                ReferredByBcId stays NULL and nobody gets HasReferred.
 *   ROOT         no code and no tree to join (the very first BC, or every tree is blocked by the
 *                same-person rule): the BC starts a new tree.
 */
final class SponsorDecision
{
    public const REFERRAL = 'REFERRAL';
    public const AUTO_ASSIGN = 'AUTO_ASSIGN';
    public const ROOT = 'ROOT';

    private function __construct(
        public readonly string $mode,
        public readonly ?int $sponsorBcId,
    ) {
    }

    public static function referral(int $referrerBcId): self
    {
        return new self(self::REFERRAL, $referrerBcId);
    }

    public static function autoAssign(int $entryBcId): self
    {
        return new self(self::AUTO_ASSIGN, $entryBcId);
    }

    public static function root(): self
    {
        return new self(self::ROOT, null);
    }

    /** Marketing referral (commission credit). Only a code the member typed counts. */
    public function referredByBcId(): ?int
    {
        return $this->mode === self::REFERRAL ? $this->sponsorBcId : null;
    }
}
