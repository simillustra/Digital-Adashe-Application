<?php
declare(strict_types=1);

namespace Adashe\Domain\Board;

/** Outcome of PlacementService::place (Domain Rules §8.1). */
final class PlacementResult
{
    public function __construct(
        public readonly int $boardContributionId,
        public readonly SponsorDecision $decision,
        public readonly ?int $placementParentBcId,   // null only for a ROOT
        public readonly ?string $side,               // LEFT | RIGHT, null for a ROOT
        public readonly int $depthBelowSponsor,      // 1 = direct child of the sponsor, 0 for a ROOT
    ) {
    }

    /** Placed below one of the sponsor's downlines because the sponsor already had 2 directs (§5.1). */
    public function isSpillover(): bool
    {
        return $this->placementParentBcId !== null && $this->placementParentBcId !== $this->decision->sponsorBcId;
    }
}
