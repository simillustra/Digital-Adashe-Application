<?php
declare(strict_types=1);

namespace Adashe\Application\Board;

use Adashe\Domain\Board\PlacementPolicy;
use Adashe\Domain\Board\SponsorDecision;
use Adashe\Http\Exception\ApiException;
use Adashe\Infrastructure\Persistence\BoardContributionRepository;

/**
 * ReferralService.resolveSponsor (Domain Rules §4, §8.1): decides WHERE the placement search starts.
 *
 * - Valid code    -> REFERRAL. The referrer BC must exist, be ACTIVE and belong to someone else.
 * - Invalid code  -> 400 VALIDATION_ERROR with a clear message (unknown code, or the BC is no longer
 *                    ACTIVE). The member is never silently re-assigned (§4.1): to be auto-assigned they
 *                    resubmit without a code.
 * - Own code      -> 422 BUSINESS_RULE_VIOLATION (PHASE3_NOTES D4: the L2 bonus is for referring a person).
 * - No code       -> AUTO_ASSIGN (§4.2). Deterministic: try the entry candidates in order and take the first
 *                    whose tree has an eligible open slot under the placement rules (PlacementPolicy:
 *                    breadth-first, LEFT before RIGHT, max 2 directs, same-person rule).
 *                    Entry candidates: system_setting PLACEMENT_ENTRY_BC_UUID when it names an ACTIVE BC,
 *                    then every ACTIVE root BC, oldest first.
 *                    No candidate (the first BC ever, or all trees blocked by the same-person rule) -> ROOT.
 *
 * Must run inside the create transaction while holding the placement lock, so the decision cannot go
 * stale before PlacementService::place uses it.
 */
final class ReferralService
{
    public function __construct(private readonly BoardContributionRepository $bcs)
    {
    }

    public function resolveSponsor(?string $referralCode, int $newPersonalIdentityId): SponsorDecision
    {
        if ($referralCode !== null) {
            $referrer = $this->bcs->findByReferralCodeForUpdate($referralCode);
            if ($referrer === null) {
                throw self::invalid('The referral code does not exist.');
            }
            if ((int) $referrer['PersonalIdentityId'] === $newPersonalIdentityId) {
                throw new ApiException(422, 'BUSINESS_RULE_VIOLATION', 'You cannot use your own referral code.',
                    ['ReferralCode' => ['Self-referral is not allowed.']]);
            }
            if ($referrer['Status'] !== 'ACTIVE') {
                throw self::invalid('The referral code is no longer active.');
            }
            return SponsorDecision::referral((int) $referrer['Id']);
        }

        $policy = new PlacementPolicy($this->bcs);
        foreach ($this->bcs->autoAssignEntryCandidates() as $entryId) {
            if ($policy->findSlot($entryId, $newPersonalIdentityId) !== null) {
                return SponsorDecision::autoAssign($entryId);
            }
        }
        return SponsorDecision::root();
    }

    /**
     * Where the new BC of an L9 reinsertion goes (Domain Rules §7 "place new BC via same placement engine").
     * Same entry candidates and search as auto-assignment (configured entry node, then ACTIVE roots oldest
     * first); the new BC itself is never its own entry. No eligible slot anywhere -> ROOT.
     */
    public function resolveForReinsertion(int $newBcId, int $personalIdentityId): SponsorDecision
    {
        $policy = new PlacementPolicy($this->bcs);
        foreach ($this->bcs->autoAssignEntryCandidates() as $entryId) {
            if ($entryId !== $newBcId && $policy->findSlot($entryId, $personalIdentityId) !== null) {
                return SponsorDecision::reinsertion($entryId);
            }
        }
        return SponsorDecision::root();
    }

    private static function invalid(string $reason): ApiException
    {
        return new ApiException(400, 'VALIDATION_ERROR', 'Invalid referral code. ' . $reason
            . ' Check the code, or leave it empty to be placed automatically.', ['ReferralCode' => [$reason]]);
    }
}
