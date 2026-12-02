-- =============================================================================
-- 0018 · Stored functions
-- PRD §4: fn_GetPayoutAmount (4.1), fn_GetMinPartnersForLevel (4.2),
--         fn_GetBoardName (4.3), fn_GenerateUuid (4.4), fn_CountDownlines (4.5)
--
-- fn_GetPayoutAmount is the single source of truth for GROSS payout amounts.
-- Values are copied verbatim from the PRD — do not edit without a PRD change.
--   L2 1250.00 is the referral bonus; it is only PAID when HasReferred = 1
--   (enforced in sp_AdvanceBoardLevel, not here).
--   L9 375000.00 is GROSS; the 5000.00 reinsertion fee is deducted by the
--   caller, giving a net wallet credit of 370000.00.
--
-- Binary-logging note: every function declares DETERMINISTIC / NO SQL /
-- READS SQL DATA (avoids error 1418). Creating stored functions still needs
-- SUPER while binary logging is ON and log_bin_trust_function_creators = OFF
-- (error 1419) — run migrations as the migration/owner account (Laragon
-- `root`), not the restricted runtime user. See database/README.md.
-- =============================================================================

DROP FUNCTION IF EXISTS fn_GetPayoutAmount;
DROP FUNCTION IF EXISTS fn_GetMinPartnersForLevel;
DROP FUNCTION IF EXISTS fn_GetBoardName;
DROP FUNCTION IF EXISTS fn_GenerateUuid;
DROP FUNCTION IF EXISTS fn_CountDownlines;

DELIMITER $$

-- 4.1 -------------------------------------------------------------------------
CREATE FUNCTION fn_GetPayoutAmount(p_Level VARCHAR(5))
RETURNS DECIMAL(15,2)
DETERMINISTIC
NO SQL
COMMENT 'PRD 4.1 — gross payout per level (single source of truth)'
BEGIN
    RETURN CASE p_Level
        WHEN 'L2' THEN 1250.00
        WHEN 'L3' THEN 7500.00
        WHEN 'L4' THEN 5000.00
        WHEN 'L5' THEN 15000.00
        WHEN 'L6' THEN 12500.00
        WHEN 'L7' THEN 62500.00
        WHEN 'L8' THEN 62500.00
        WHEN 'L9' THEN 375000.00
        ELSE 0.00
    END;
END$$

-- 4.2 -------------------------------------------------------------------------
CREATE FUNCTION fn_GetMinPartnersForLevel(p_Level VARCHAR(5))
RETURNS INT UNSIGNED
DETERMINISTIC
NO SQL
COMMENT 'PRD 4.2 — minimum partners under a BC to reach the level'
BEGIN
    RETURN CASE p_Level
        WHEN 'L1' THEN 1
        WHEN 'L2' THEN 4
        WHEN 'L3' THEN 8
        WHEN 'L4' THEN 16
        WHEN 'L5' THEN 32
        WHEN 'L6' THEN 64
        WHEN 'L7' THEN 128
        WHEN 'L8' THEN 256
        WHEN 'L9' THEN 512
        ELSE 0
    END;
END$$

-- 4.3 -------------------------------------------------------------------------
CREATE FUNCTION fn_GetBoardName(p_Level VARCHAR(5))
RETURNS VARCHAR(20)
DETERMINISTIC
NO SQL
COMMENT 'PRD 4.3 — level code to board name'
BEGIN
    RETURN CASE p_Level
        WHEN 'L1' THEN 'Bronze-3'
        WHEN 'L2' THEN 'Bronze-2'
        WHEN 'L3' THEN 'Bronze-1'
        WHEN 'L4' THEN 'Silver-2'
        WHEN 'L5' THEN 'Silver-1'
        WHEN 'L6' THEN 'Gold-2'
        WHEN 'L7' THEN 'Gold-1'
        WHEN 'L8' THEN 'Platinum-2'
        WHEN 'L9' THEN 'Platinum-1'
        ELSE 'Unknown'
    END;
END$$

-- 4.4 -------------------------------------------------------------------------
CREATE FUNCTION fn_GenerateUuid()
RETURNS CHAR(36)
NOT DETERMINISTIC
NO SQL
COMMENT 'PRD 4.4 — convenience wrapper around UUID()'
BEGIN
    RETURN UUID();
END$$

-- 4.5 -------------------------------------------------------------------------
-- PRD marks this as a placeholder: counts DIRECT downlines only. Full-depth
-- counting is left to the application layer (PRD: "application layer preferred
-- for deep trees") and will be addressed with placement in Phase 3.
CREATE FUNCTION fn_CountDownlines(p_BcId BIGINT UNSIGNED)
RETURNS INT UNSIGNED
READS SQL DATA
COMMENT 'PRD 4.5 — placeholder: direct downline count'
BEGIN
    DECLARE v_Count INT UNSIGNED DEFAULT 0;
    SELECT COUNT(*) INTO v_Count
      FROM board_contribution
     WHERE UplineBcId = p_BcId AND DeletedAt IS NULL;
    RETURN v_Count;
END$$

DELIMITER ;
