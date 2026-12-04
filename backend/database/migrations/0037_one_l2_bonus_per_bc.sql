-- =============================================================================
-- 0037 · One L2 referral bonus per Board Contribution                  (Phase 4)
--
-- The user's Phase 4 spec (2026-12-04) lists "already paid" among the reasons a
-- referral commission recipient is ineligible (Domain Rules §6 "commission already
-- satisfied"). Applied to every recipient, the direct referrer AND the upline that a
-- fallback would go to:
--
--   a BC receives at most ONE L2 referral bonus (1250.00) per cycle — its own
--   (REFERRAL_BONUS) or one re-allocated to it (REFERRAL_BONUS_FALLBACK).
--
-- * fn_ReferralCommissionIneligibility returns 'ALREADY_PAID' when ReferralBonusPaid = 1.
--   CommissionService sets ReferralBonusPaid = 1 on the BC that receives a fallback.
-- * The database guard goes back to 0033's uq_pl_bc_level (BoardContributionId, Level):
--   one payout row per BC per level, fallback rows included. 0036's
--   uq_pl_bc_level_source and its SourceKey column are no longer needed.
-- A new cycle (reinsertion) is a new BC with ReferralBonusPaid = 0, so it can earn again.
--
-- Pre-check (must return no rows):
--   SELECT BoardContributionId, Level, COUNT(*) FROM payout_ledger GROUP BY 1, 2 HAVING COUNT(*) > 1;
-- =============================================================================

UPDATE board_contribution b
   SET b.ReferralBonusPaid = 1
 WHERE b.ReferralBonusPaid = 0
   AND EXISTS (SELECT 1 FROM payout_ledger pl WHERE pl.BoardContributionId = b.Id AND pl.Level = 'L2');

ALTER TABLE payout_ledger
    ADD UNIQUE KEY uq_pl_bc_level (BoardContributionId, Level);
ALTER TABLE payout_ledger
    DROP KEY uq_pl_bc_level_source,
    DROP COLUMN SourceKey;

DROP FUNCTION IF EXISTS fn_ReferralCommissionIneligibility;

DELIMITER $$

-- Domain Rules §6 + Phase 4 spec item 4: a BC may receive a referral commission when it has referred
-- (HasReferred = 1), is ACTIVE, its member's account is ACTIVE (not SUSPENDED / CLOSED), and it has not
-- already received an L2 referral bonus in this cycle. NULL = eligible; otherwise the reason.
CREATE FUNCTION fn_ReferralCommissionIneligibility(p_BcId BIGINT UNSIGNED)
RETURNS VARCHAR(40)
READS SQL DATA
COMMENT 'Phase 4 — NULL when the BC may receive a referral commission, else the reason'
BEGIN
    DECLARE v_Found       TINYINT DEFAULT 0;
    DECLARE v_Status      VARCHAR(20);
    DECLARE v_HasReferred TINYINT;
    DECLARE v_BonusPaid   TINYINT;
    DECLARE v_Account     VARCHAR(20);

    SELECT 1, b.Status, b.HasReferred, b.ReferralBonusPaid, p.AccountStatus
      INTO v_Found, v_Status, v_HasReferred, v_BonusPaid, v_Account
      FROM board_contribution b
      JOIN personal_identity p ON p.Id = b.PersonalIdentityId
     WHERE b.Id = p_BcId AND b.DeletedAt IS NULL AND p.DeletedAt IS NULL;

    IF v_Found = 0 THEN RETURN 'BC_NOT_FOUND'; END IF;
    IF v_HasReferred <> 1 THEN RETURN 'NO_REFERRAL'; END IF;
    IF v_Status <> 'ACTIVE' THEN RETURN CONCAT('BC_', v_Status); END IF;
    IF v_Account <> 'ACTIVE' THEN RETURN CONCAT('ACCOUNT_', v_Account); END IF;
    IF v_BonusPaid = 1 THEN RETURN 'ALREADY_PAID'; END IF;
    RETURN NULL;
END$$

DELIMITER ;
