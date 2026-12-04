<?php
declare(strict_types=1);

namespace Adashe\Application\Board;

use Adashe\Domain\Board\PlacementPolicy;
use Adashe\Domain\Board\PlacementResult;
use Adashe\Domain\Board\SponsorDecision;
use Adashe\Http\Exception\ApiException;
use Adashe\Infrastructure\Persistence\AuditLogger;
use Adashe\Infrastructure\Persistence\BoardContributionRepository;
use LogicException;

/**
 * PlacementService.place (Domain Rules §5, §5.1, §8.1). Puts a new, PAID Board Contribution into the
 * binary tree below the sponsor chosen by ReferralService.
 *
 *   sponsor has < 2 directs -> direct child of the sponsor (LEFT first, then RIGHT)
 *   sponsor has 2 directs   -> SPILLOVER: breadth-first search of the sponsor's downlines, level by level,
 *                              left to right, LEFT before RIGHT; first eligible open slot wins
 *                              (PlacementPolicy documents the order and the same-person rule)
 *   ROOT decision           -> no parent; the BC starts a new tree
 *
 * Invariants enforced here (Domain Rules §6.1):
 *   - never a 3rd direct child: a node only has LeftChildBcId / RightChildBcId, the slot is claimed with
 *     "UPDATE … WHERE <slot> IS NULL", and the parent's direct-child count is re-checked first;
 *   - no duplicate placement: a BC that already has a parent or a placement_log row is refused, and
 *     placement_log.uq_plog_bc backs that up in the database;
 *   - payment gate: only a BC with a CONFIRMED contribution_payment is placed;
 *   - spillover never grants HasReferred: referral credit is ReferredByBcId (set at create), not the parent.
 *
 * Atomic: the caller owns the transaction (create + pay + place commit together or roll back) and holds
 * the placement lock. Audit: REFERRAL_ASSIGNED (sponsor chosen), PLACEMENT (every placement, incl. ROOT),
 * SPILLOVER (parent differs from sponsor). Everything is also written to placement_log.
 */
final class PlacementService
{
    public function __construct(
        private readonly BoardContributionRepository $bcs,
        private readonly AuditLogger $audit,
    ) {
    }

    public function place(int $newBcId, int $newPersonalIdentityId, SponsorDecision $decision, string $now,
                          ?string $ip = null, ?string $userAgent = null): PlacementResult
    {
        if ($this->bcs->isPlaced($newBcId)) {
            throw new LogicException("Board Contribution $newBcId is already placed.");
        }
        if (!$this->bcs->hasConfirmedPayment($newBcId)) {
            throw new ApiException(422, 'BUSINESS_RULE_VIOLATION', ContributionGate::NOT_PAID_MESSAGE);
        }

        if ($decision->mode === SponsorDecision::ROOT) {
            $result = new PlacementResult($newBcId, $decision, null, null, 0);
        } else {
            $sponsorId = (int) $decision->sponsorBcId;
            $slot = (new PlacementPolicy($this->bcs))->findSlot($sponsorId, $newPersonalIdentityId);
            if ($slot === null) {
                throw $decision->mode === SponsorDecision::REFERRAL
                    ? new ApiException(422, 'BUSINESS_RULE_VIOLATION', 'No eligible placement slot under this referral code.')
                    : new ApiException(503, 'SERVICE_UNAVAILABLE', 'Placement conflict. Please retry with the same Idempotency-Key.');
            }
            if ($this->bcs->directChildCount($slot->parentId) >= 2) {
                throw new LogicException("Board Contribution {$slot->parentId} already has 2 direct children.");
            }
            if (!$this->bcs->claimChildSlot($slot->parentId, $slot->side, $newBcId, $now)) {
                throw new ApiException(503, 'SERVICE_UNAVAILABLE', 'Placement conflict. Please retry with the same Idempotency-Key.');
            }
            $this->bcs->incrementPartnersUnder($this->bcs->ancestorIds($newBcId), $now);
            $this->bcs->setPlacementSponsor($newBcId, $sponsorId, $now);
            $result = new PlacementResult($newBcId, $decision, $slot->parentId, $slot->side, $slot->depthBelowReferrer);
        }

        $this->bcs->insertPlacementLog($result, $now);
        $this->writeAudit($result, $ip, $userAgent);
        return $result;
    }

    private function writeAudit(PlacementResult $r, ?string $ip, ?string $userAgent): void
    {
        $d = $r->decision;
        if ($d->mode !== SponsorDecision::ROOT) {
            $this->audit->log('SYSTEM', null, 'REFERRAL_ASSIGNED', 'board_contribution', $r->boardContributionId, null, [
                'Mode' => $d->mode, 'SponsorBcId' => $d->sponsorBcId, 'ReferredByBcId' => $d->referredByBcId(),
            ], $ip, $userAgent);
        }
        $this->audit->log('SYSTEM', null, 'PLACEMENT', 'board_contribution', $r->boardContributionId, null, [
            'Mode' => $d->mode, 'SponsorBcId' => $d->sponsorBcId, 'PlacementParentBcId' => $r->placementParentBcId,
            'Side' => $r->side, 'DepthBelowSponsor' => $r->depthBelowSponsor,
        ], $ip, $userAgent);
        if ($r->isSpillover()) {
            $this->audit->log('SYSTEM', null, 'SPILLOVER', 'board_contribution', $r->boardContributionId, null, [
                'SponsorBcId' => $d->sponsorBcId, 'PlacementParentBcId' => $r->placementParentBcId,
                'Side' => $r->side, 'DepthBelowSponsor' => $r->depthBelowSponsor,
            ], $ip, $userAgent);
        }
    }
}
