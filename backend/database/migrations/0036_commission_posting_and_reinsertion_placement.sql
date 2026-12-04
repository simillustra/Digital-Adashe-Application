-- =============================================================================
-- 0036 · Commission postings, fallback policy, reinsertion placement   (Phase 4)
--
-- Domain Rules addendum v1.0 §6 / §6.1 / §7 / §8.1 (CommissionService, ReinsertionService):
--
--  * commission_posting — the "commission_ledger" of §6: ONE row per referral commission
--    earned by an advancing BC (today only the L2 referral bonus, 1250.00). It says who
--    received it: the BC itself (DIRECT), the next eligible referral upline (UPLINE) or the
--    cooperative surplus / risk fund (SURPLUS). uq_cpost_source_level makes a second
--    posting for the same BC and level impossible: "never double-pay the same bonus".
--
--  * payout_ledger.SourceBcId + TxnType (generated, so it can never disagree with the row)
--    — "commission rows … with clear TxnType" (§6):
--      LEVEL_PAYOUT             L3..L9 level payouts (unchanged)
--      REFERRAL_BONUS           L2 bonus paid to the BC that referred (HasReferred = 1)
--      REFERRAL_BONUS_FALLBACK  L2 bonus re-allocated to an upline because the BC that
--                               earned it was not eligible; SourceBcId = that BC
--                               (SourceBcId is NULL for a BC's own payouts)
--    uq_pl_bc_level (0033) becomes uq_pl_bc_level_source: still ONE payout per BC per level
--    for its own payouts (SourceKey = the BC itself), plus at most one fallback row per
--    (beneficiary, source BC).
--
--  * fn_ReferralCommissionIneligibility(bc) — single definition of "eligible for a referral
--    commission" (§6 "policy, status SUSPENDED, …"): NULL = eligible, otherwise the reason.
--    Used by sp_AdvanceBoardLevel (the advancing BC) and by CommissionService (the uplines).
--
--  * sp_AdvanceBoardLevel — same signature, amounts and audit as before; at L2 with
--    HasReferred = 1 it now also writes the commission_posting. When the BC is NOT eligible,
--    no payout row is written for it; the posting is left PENDING_FALLBACK in the SAME
--    transaction, and CommissionService resolves it (never lost, never paid twice).
--
--  * system_setting COMMISSION_FALLBACK_POLICY (§6 "must be explicit in system_setting"):
--      UPLINE   next eligible upline with referral rights, else surplus / risk fund (default, §6 order)
--      SURPLUS  straight to the cooperative surplus / risk fund
--
--  * placement_log.Mode REINSERTION — the new BC created by reinsertion is placed by
--    PlacementService (§7 "place new BC via same placement engine").
--
-- No amount changes: L2 = fn_GetPayoutAmount('L2') = 1250.00 or nothing.
-- =============================================================================

-- ---------------------------------------------------------------- payout_ledger

ALTER TABLE payout_ledger
    ADD COLUMN SourceBcId BIGINT UNSIGNED NULL DEFAULT NULL AFTER IsReferralBonus,
    ADD COLUMN TxnType    VARCHAR(30) AS (CASE
                              WHEN IsReferralBonus = 0 THEN 'LEVEL_PAYOUT'
                              WHEN SourceBcId IS NULL OR SourceBcId = BoardContributionId THEN 'REFERRAL_BONUS'
                              ELSE 'REFERRAL_BONUS_FALLBACK' END) STORED AFTER IsReferralBonus,
    ADD COLUMN SourceKey  BIGINT UNSIGNED AS (COALESCE(SourceBcId, BoardContributionId)) STORED AFTER SourceBcId,
    ADD KEY idx_pl_source (SourceBcId),
    ADD KEY idx_pl_txn_type (TxnType),
    ADD CONSTRAINT fk_pl_source FOREIGN KEY (SourceBcId) REFERENCES board_contribution (Id),
    -- a payout for ANOTHER BC (fallback) can only be the L2 referral bonus
    ADD CONSTRAINT ck_pl_source CHECK (SourceBcId IS NULL OR SourceBcId = BoardContributionId
                                       OR (IsReferralBonus = 1 AND Level = 'L2'));

ALTER TABLE payout_ledger
    ADD UNIQUE KEY uq_pl_bc_level_source (BoardContributionId, Level, SourceKey);
ALTER TABLE payout_ledger
    DROP KEY uq_pl_bc_level;

-- ---------------------------------------------------------------- commission_posting

CREATE TABLE commission_posting (
    Id                             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    Uuid                           CHAR(36)        NOT NULL,
    SourceBcId                     BIGINT UNSIGNED NOT NULL,          -- the advancing BC (the direct referrer)
    Level                          VARCHAR(5)      NOT NULL,
    CommissionType                 VARCHAR(30)     NOT NULL DEFAULT 'REFERRAL_BONUS',
    Amount                         DECIMAL(15,2)   NOT NULL,
    Status                         VARCHAR(20)     NOT NULL,          -- PENDING_FALLBACK | POSTED
    Outcome                        VARCHAR(20)     NULL DEFAULT NULL, -- DIRECT | UPLINE | SURPLUS
    IneligibleReason               VARCHAR(40)     NULL DEFAULT NULL, -- why the source BC could not be paid
    PolicyApplied                  VARCHAR(20)     NULL DEFAULT NULL, -- COMMISSION_FALLBACK_POLICY used
    BeneficiaryBcId                BIGINT UNSIGNED NULL DEFAULT NULL,
    BeneficiaryPersonalIdentityId  BIGINT UNSIGNED NULL DEFAULT NULL,
    PayoutLedgerId                 BIGINT UNSIGNED NULL DEFAULT NULL,
    RiskFundLedgerId               BIGINT UNSIGNED NULL DEFAULT NULL,
    CreatedAt                      DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    ResolvedAt                     DATETIME(3)     NULL DEFAULT NULL,

    PRIMARY KEY (Id),
    UNIQUE KEY uq_cpost_uuid (Uuid),
    UNIQUE KEY uq_cpost_source_level (SourceBcId, Level),
    UNIQUE KEY uq_cpost_payout (PayoutLedgerId),
    UNIQUE KEY uq_cpost_risk_fund (RiskFundLedgerId),
    KEY idx_cpost_status (Status),
    KEY idx_cpost_beneficiary (BeneficiaryBcId),
    KEY idx_cpost_beneficiary_pi (BeneficiaryPersonalIdentityId),

    CONSTRAINT fk_cpost_source      FOREIGN KEY (SourceBcId)                    REFERENCES board_contribution (Id),
    CONSTRAINT fk_cpost_beneficiary FOREIGN KEY (BeneficiaryBcId)               REFERENCES board_contribution (Id),
    CONSTRAINT fk_cpost_ben_pi      FOREIGN KEY (BeneficiaryPersonalIdentityId) REFERENCES personal_identity (Id),
    CONSTRAINT fk_cpost_payout      FOREIGN KEY (PayoutLedgerId)                REFERENCES payout_ledger (Id),
    CONSTRAINT fk_cpost_risk_fund   FOREIGN KEY (RiskFundLedgerId)              REFERENCES risk_fund_ledger (Id),

    CONSTRAINT ck_cpost_type    CHECK (CommissionType IN ('REFERRAL_BONUS')),
    CONSTRAINT ck_cpost_level   CHECK (Level = 'L2'),
    CONSTRAINT ck_cpost_amount  CHECK (Amount = 1250.00),                 -- PRD: 0 or 1250 only, never partial
    CONSTRAINT ck_cpost_status  CHECK (Status IN ('PENDING_FALLBACK','POSTED')),
    CONSTRAINT ck_cpost_policy  CHECK (PolicyApplied IS NULL OR PolicyApplied IN ('UPLINE','SURPLUS')),
    CONSTRAINT ck_cpost_shape   CHECK (
           (Status = 'PENDING_FALLBACK' AND Outcome IS NULL AND IneligibleReason IS NOT NULL
                AND PayoutLedgerId IS NULL AND RiskFundLedgerId IS NULL AND BeneficiaryBcId IS NULL)
        OR (Status = 'POSTED' AND Outcome = 'DIRECT' AND IneligibleReason IS NULL AND BeneficiaryBcId = SourceBcId
                AND PayoutLedgerId IS NOT NULL AND RiskFundLedgerId IS NULL)
        OR (Status = 'POSTED' AND Outcome = 'UPLINE' AND IneligibleReason IS NOT NULL AND BeneficiaryBcId IS NOT NULL
                AND BeneficiaryBcId <> SourceBcId AND PayoutLedgerId IS NOT NULL AND RiskFundLedgerId IS NULL)
        OR (Status = 'POSTED' AND Outcome = 'SURPLUS' AND IneligibleReason IS NOT NULL AND BeneficiaryBcId IS NULL
                AND PayoutLedgerId IS NULL AND RiskFundLedgerId IS NOT NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC;

-- Existing L2 bonuses (dev / test data from before this migration) get their DIRECT posting.
INSERT INTO commission_posting (Uuid, SourceBcId, Level, Amount, Status, Outcome, BeneficiaryBcId,
                                BeneficiaryPersonalIdentityId, PayoutLedgerId, CreatedAt, ResolvedAt)
SELECT UUID(), pl.BoardContributionId, 'L2', pl.GrossAmount, 'POSTED', 'DIRECT', pl.BoardContributionId,
       pl.PersonalIdentityId, pl.Id, pl.CreatedAt, pl.CreatedAt
  FROM payout_ledger pl
 WHERE pl.TxnType = 'REFERRAL_BONUS'
   AND NOT EXISTS (SELECT 1 FROM commission_posting c WHERE c.SourceBcId = pl.BoardContributionId AND c.Level = 'L2');

-- ---------------------------------------------------------------- placement_log

ALTER TABLE placement_log DROP CHECK ck_plog_mode;
ALTER TABLE placement_log
    ADD CONSTRAINT ck_plog_mode CHECK (Mode IN ('REFERRAL','AUTO_ASSIGN','ROOT','REINSERTION'));

-- ---------------------------------------------------------------- setting

INSERT INTO system_setting (SettingKey, SettingValue, Description) VALUES
    ('COMMISSION_FALLBACK_POLICY', 'UPLINE',
     'When the BC that earned the L2 referral bonus is not eligible: UPLINE = next eligible referral upline, else surplus/risk fund; SURPLUS = surplus/risk fund')
ON DUPLICATE KEY UPDATE SettingKey = SettingKey;

-- ---------------------------------------------------------------- routines

DROP FUNCTION IF EXISTS fn_ReferralCommissionIneligibility;
DROP PROCEDURE IF EXISTS sp_AdvanceBoardLevel;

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

-- -----------------------------------------------------------------------------
-- 5.3 sp_AdvanceBoardLevel  (redefined by 0036; signature, amounts and audit unchanged)
--   Gross  = fn_GetPayoutAmount(new level); Fee = 5000.00 at L9 only
--   L2     = 1250.00 ONLY IF HasReferred = 1; otherwise no payout row.
--            HasReferred = 1 and eligible  -> REFERRAL_BONUS row + commission_posting DIRECT
--            HasReferred = 1, not eligible -> no row; commission_posting PENDING_FALLBACK
--                                             (CommissionService applies COMMISSION_FALLBACK_POLICY)
-- The minimum-partner check stays in the application (ProgressionService).
-- -----------------------------------------------------------------------------
CREATE PROCEDURE sp_AdvanceBoardLevel(
    IN p_BcId     BIGINT UNSIGNED,
    IN p_NewLevel VARCHAR(5)
)
MODIFIES SQL DATA
BEGIN
    DECLARE v_OldLevel    VARCHAR(5) DEFAULT NULL;
    DECLARE v_Status      VARCHAR(20) DEFAULT NULL;
    DECLARE v_PiId        BIGINT UNSIGNED;
    DECLARE v_HasReferred TINYINT;
    DECLARE v_Gross       DECIMAL(15,2);
    DECLARE v_Fee         DECIMAL(15,2) DEFAULT 0.00;
    DECLARE v_Net         DECIMAL(15,2);
    DECLARE v_IsReferral  TINYINT DEFAULT 0;
    DECLARE v_PayoutId    BIGINT UNSIGNED DEFAULT NULL;
    DECLARE v_Ineligible  VARCHAR(40) DEFAULT NULL;
    DECLARE v_Commission  VARCHAR(20) DEFAULT NULL;

    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN ROLLBACK; RESIGNAL; END;

    START TRANSACTION;

    SELECT CurrentLevel, Status, PersonalIdentityId, HasReferred
      INTO v_OldLevel, v_Status, v_PiId, v_HasReferred
      FROM board_contribution
     WHERE Id = p_BcId AND DeletedAt IS NULL
       FOR UPDATE;

    -- [GUARD] BC must exist and be ACTIVE
    IF v_OldLevel IS NULL THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Board contribution not found';
    END IF;
    IF v_Status <> 'ACTIVE' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Board contribution is not ACTIVE';
    END IF;

    -- [GUARD] only one step at a time: L(n) -> L(n+1), max L9
    IF p_NewLevel NOT IN ('L2','L3','L4','L5','L6','L7','L8','L9')
       OR CAST(SUBSTRING(p_NewLevel,2) AS UNSIGNED) <> CAST(SUBSTRING(v_OldLevel,2) AS UNSIGNED) + 1 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invalid level transition: must advance exactly one level';
    END IF;

    SET v_Gross = fn_GetPayoutAmount(p_NewLevel);
    IF p_NewLevel = 'L9' THEN SET v_Fee = 5000.00; END IF;
    SET v_Net = v_Gross - v_Fee;

    -- L2 referral bonus only if HasReferred; paid to the BC only if it is eligible (Domain Rules §6)
    IF p_NewLevel = 'L2' AND v_HasReferred = 1 THEN
        SET v_IsReferral = 1;
        SET v_Ineligible = fn_ReferralCommissionIneligibility(p_BcId);
        SET v_Commission = IF(v_Ineligible IS NULL, 'DIRECT', 'PENDING_FALLBACK');
    ELSEIF p_NewLevel = 'L2' AND v_HasReferred = 0 THEN
        SET v_Gross = 0; SET v_Net = 0;   -- no bonus
    END IF;

    UPDATE board_contribution
       SET CurrentLevel = p_NewLevel,
           BoardName    = fn_GetBoardName(p_NewLevel),
           UpdatedAt    = NOW(3)
     WHERE Id = p_BcId;

    IF v_Gross > 0 AND (v_Commission IS NULL OR v_Commission = 'DIRECT') THEN
        INSERT INTO payout_ledger (
            Uuid, BoardContributionId, PersonalIdentityId, Level, BoardName,
            GrossAmount, ReinsertionFee, NetAmount, IsReferralBonus, Status, CreatedAt, UpdatedAt
        ) VALUES (
            UUID(), p_BcId, v_PiId, p_NewLevel, fn_GetBoardName(p_NewLevel),
            v_Gross, v_Fee, v_Net, v_IsReferral, 'CALCULATED', NOW(3), NOW(3)
        );
        SET v_PayoutId = LAST_INSERT_ID();

        IF v_IsReferral = 1 THEN
            UPDATE board_contribution SET ReferralBonusPaid = 1 WHERE Id = p_BcId;
            INSERT INTO commission_posting (Uuid, SourceBcId, Level, Amount, Status, Outcome, BeneficiaryBcId,
                                            BeneficiaryPersonalIdentityId, PayoutLedgerId, CreatedAt, ResolvedAt)
            VALUES (UUID(), p_BcId, p_NewLevel, v_Gross, 'POSTED', 'DIRECT', p_BcId, v_PiId, v_PayoutId, NOW(3), NOW(3));
        END IF;
    ELSEIF v_Commission = 'PENDING_FALLBACK' THEN
        INSERT INTO commission_posting (Uuid, SourceBcId, Level, Amount, Status, IneligibleReason, CreatedAt)
        VALUES (UUID(), p_BcId, p_NewLevel, v_Gross, 'PENDING_FALLBACK', v_Ineligible, NOW(3));
        SET v_Gross = 0; SET v_Net = 0;    -- nothing is paid to THIS BC
    END IF;

    INSERT INTO audit_log (ActorType, Action, EntityType, EntityId, OldValues, NewValues, CreatedAt)
    VALUES ('SYSTEM', 'LEVEL_ADVANCED', 'board_contribution', p_BcId,
            JSON_OBJECT('Level', v_OldLevel),
            JSON_OBJECT('Level', p_NewLevel,
                        'PayoutLedgerId', v_PayoutId,
                        'GrossAmount', v_Gross, 'ReinsertionFee', v_Fee, 'NetAmount', v_Net,
                        'IsReferralBonus', v_IsReferral,
                        'Commission', v_Commission, 'IneligibleReason', v_Ineligible),
            NOW(3));

    COMMIT;
END$$

DELIMITER ;
