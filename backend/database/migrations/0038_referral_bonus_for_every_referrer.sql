-- =============================================================================
-- 0038 · Revert 0037: an upline that already had its own L2 bonus still receives
--        a fallback bonus                                               (Phase 4)
--
-- The user's decision (2026-12-04, Phase 4 thread): "every one who directly refers
-- gets the referral bonus irrespective of the number of times". 0037 made "already
-- paid" an ineligibility reason, which sent most fallbacks to the surplus fund.
-- This restores the 0036 behaviour:
--
-- * fn_ReferralCommissionIneligibility: BC ACTIVE, HasReferred = 1, member account
--   ACTIVE. ReferralBonusPaid is no longer an ineligibility reason.
-- * payout_ledger: a BC keeps ONE payout of its own per level (SourceKey = itself),
--   and may also hold fallback L2 rows, one per source BC (uq_pl_bc_level_source).
-- * Each source BC's L2 bonus is still posted exactly once (uq_cpost_source_level).
-- The PRD amount is unchanged: 1250.00 per L2 advance of a BC with HasReferred = 1.
-- =============================================================================

ALTER TABLE payout_ledger
    ADD COLUMN SourceKey BIGINT UNSIGNED AS (COALESCE(SourceBcId, BoardContributionId)) STORED AFTER SourceBcId;
ALTER TABLE payout_ledger
    ADD UNIQUE KEY uq_pl_bc_level_source (BoardContributionId, Level, SourceKey);
ALTER TABLE payout_ledger
    DROP KEY uq_pl_bc_level;

DROP FUNCTION IF EXISTS fn_ReferralCommissionIneligibility;

DELIMITER $$

-- Domain Rules §6: a BC may receive a referral commission when it has referred (HasReferred = 1),
-- is ACTIVE, and its member's account is ACTIVE. NULL = eligible; otherwise the reason.
CREATE FUNCTION fn_ReferralCommissionIneligibility(p_BcId BIGINT UNSIGNED)
RETURNS VARCHAR(40)
READS SQL DATA
COMMENT 'Phase 4 — NULL when the BC may receive a referral commission, else the reason'
BEGIN
    DECLARE v_Found       TINYINT DEFAULT 0;
    DECLARE v_Status      VARCHAR(20);
    DECLARE v_HasReferred TINYINT;
    DECLARE v_Account     VARCHAR(20);

    SELECT 1, b.Status, b.HasReferred, p.AccountStatus
      INTO v_Found, v_Status, v_HasReferred, v_Account
      FROM board_contribution b
      JOIN personal_identity p ON p.Id = b.PersonalIdentityId
     WHERE b.Id = p_BcId AND b.DeletedAt IS NULL AND p.DeletedAt IS NULL;

    IF v_Found = 0 THEN RETURN 'BC_NOT_FOUND'; END IF;
    IF v_HasReferred <> 1 THEN RETURN 'NO_REFERRAL'; END IF;
    IF v_Status <> 'ACTIVE' THEN RETURN CONCAT('BC_', v_Status); END IF;
    IF v_Account <> 'ACTIVE' THEN RETURN CONCAT('ACCOUNT_', v_Account); END IF;
    RETURN NULL;
END$$

DELIMITER ;
