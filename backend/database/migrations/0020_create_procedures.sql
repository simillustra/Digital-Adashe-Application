-- =============================================================================
-- 0020 · Stored procedures
-- PRD §5.1 – §5.7. Signatures (names, IN/OUT params) are exactly as the PRD.
-- Bodies follow the PRD. Additions are limited to:
--   [GUARD]  defensive validation that rejects invalid / replayed calls
--            (no business amount or rule is changed)
--   [AUDIT]  audit_log rows where the PRD body had none
--            (global rule: every state-changing action -> audit_log)
-- Every addition is tagged inline. See database/PHASE1_NOTES.md.
--
-- Status per procedure:
--   sp_CreatePersonalIdentity    FULL
--   sp_CreateBoardContribution   FULL   (placement deliberately separate, per PRD)
--   sp_AdvanceBoardLevel         FULL   (partner-count check is app layer, Phase 4)
--   sp_ProcessReinsertion        FULL
--   sp_RecordPayoutPaid          FULL
--   sp_PlaceInMatrix             DOCUMENTED STUB (direct L/R slot only; spill-over
--                                search + MatrixId/PositionInMatrix = Phase 3)
--   sp_AllocateSurplusToRiskFund FULL
-- =============================================================================

DROP PROCEDURE IF EXISTS sp_CreatePersonalIdentity;
DROP PROCEDURE IF EXISTS sp_CreateBoardContribution;
DROP PROCEDURE IF EXISTS sp_AdvanceBoardLevel;
DROP PROCEDURE IF EXISTS sp_ProcessReinsertion;
DROP PROCEDURE IF EXISTS sp_RecordPayoutPaid;
DROP PROCEDURE IF EXISTS sp_PlaceInMatrix;
DROP PROCEDURE IF EXISTS sp_AllocateSurplusToRiskFund;

DELIMITER $$

-- -----------------------------------------------------------------------------
-- 5.1 sp_CreatePersonalIdentity
-- Registers a new Personal Identity. Unique Phone / GovIdNumber are enforced
-- by uq_pi_phone / uq_pi_govid (duplicate -> SQLSTATE 23000, error 1062).
-- -----------------------------------------------------------------------------
CREATE PROCEDURE sp_CreatePersonalIdentity(
    IN  p_FullName     VARCHAR(150),
    IN  p_Phone        VARCHAR(20),
    IN  p_Email        VARCHAR(150),
    IN  p_GovIdType    VARCHAR(30),
    IN  p_GovIdNumber  VARCHAR(50),
    IN  p_PasswordHash VARCHAR(255),
    OUT p_NewId        BIGINT UNSIGNED,
    OUT p_NewUuid      CHAR(36)
)
MODIFIES SQL DATA
BEGIN
    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        ROLLBACK;
        RESIGNAL;
    END;

    START TRANSACTION;

    SET p_NewUuid = UUID();

    INSERT INTO personal_identity (
        Uuid, FullName, Phone, Email, GovIdType, GovIdNumber, PasswordHash,
        KycStatus, AccountStatus, CreatedAt, UpdatedAt
    ) VALUES (
        p_NewUuid, p_FullName, p_Phone, p_Email, p_GovIdType, p_GovIdNumber,
        p_PasswordHash, 'PENDING', 'ACTIVE', NOW(3), NOW(3)
    );

    SET p_NewId = LAST_INSERT_ID();

    INSERT INTO audit_log (ActorType, ActorId, Action, EntityType, EntityId, CreatedAt)
    VALUES ('SYSTEM', NULL, 'IDENTITY_CREATED', 'personal_identity', p_NewId, NOW(3));

    COMMIT;
END$$

-- -----------------------------------------------------------------------------
-- 5.2 sp_CreateBoardContribution
-- Creates a BC after contribution payment is confirmed. KYC must be VERIFIED.
-- Placement into a matrix is a separate step (sp_PlaceInMatrix), per PRD.
-- -----------------------------------------------------------------------------
CREATE PROCEDURE sp_CreateBoardContribution(
    IN  p_PersonalIdentityId BIGINT UNSIGNED,
    IN  p_ReferredByBcId     BIGINT UNSIGNED,    -- NULL if organic
    IN  p_PaymentMethod      VARCHAR(30),
    IN  p_PaymentReference   VARCHAR(100),
    OUT p_NewBcId            BIGINT UNSIGNED,
    OUT p_NewBcUuid          CHAR(36),
    OUT p_ReferralCode       VARCHAR(20)
)
MODIFIES SQL DATA
BEGIN
    DECLARE v_KycStatus VARCHAR(20) DEFAULT NULL;
    DECLARE v_Contribution DECIMAL(15,2) DEFAULT 5000.00;   -- PRD: always 5000

    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN ROLLBACK; RESIGNAL; END;

    START TRANSACTION;

    SELECT KycStatus INTO v_KycStatus
      FROM personal_identity
     WHERE Id = p_PersonalIdentityId AND DeletedAt IS NULL
       FOR UPDATE;                                           -- [GUARD] lock row for TotalContributed update

    IF v_KycStatus IS NULL OR v_KycStatus <> 'VERIFIED' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'KYC not verified';
    END IF;

    SET p_NewBcUuid    = UUID();
    SET p_ReferralCode = UPPER(SUBSTRING(REPLACE(UUID(),'-',''),1,10));

    INSERT INTO board_contribution (
        Uuid, PersonalIdentityId, ReferralCode, ReferredByBcId,
        CycleNumber, CurrentLevel, BoardName, ContributionAmount,
        ContributionStatus, ContributionReceivedAt,          -- [GUARD] ReceivedAt set alongside RECEIVED
        Status, HasReferred, CreatedAt, UpdatedAt
    ) VALUES (
        p_NewBcUuid, p_PersonalIdentityId, p_ReferralCode, p_ReferredByBcId,
        1, 'L1', fn_GetBoardName('L1'), v_Contribution,
        'RECEIVED', NOW(3),
        'ACTIVE', 0, NOW(3), NOW(3)
    );

    SET p_NewBcId = LAST_INSERT_ID();

    INSERT INTO contribution_payment (
        Uuid, BoardContributionId, PersonalIdentityId, Amount,
        PaymentMethod, PaymentReference, Status, ConfirmedAt, CreatedAt
    ) VALUES (
        UUID(), p_NewBcId, p_PersonalIdentityId, v_Contribution,
        p_PaymentMethod, p_PaymentReference, 'CONFIRMED', NOW(3), NOW(3)
    );

    -- Mark referrer as HasReferred if applicable
    IF p_ReferredByBcId IS NOT NULL THEN
        UPDATE board_contribution
           SET HasReferred = 1, UpdatedAt = NOW(3)
         WHERE Id = p_ReferredByBcId;

        INSERT INTO referral_event (ReferrerBcId, ReferredBcId, BonusAmount, CreatedAt)
        VALUES (p_ReferredByBcId, p_NewBcId, fn_GetPayoutAmount('L2'), NOW(3));
    END IF;

    -- Placement into matrix is handled by application / separate worker
    -- calling sp_PlaceInMatrix

    UPDATE personal_identity
       SET TotalContributed = TotalContributed + v_Contribution, UpdatedAt = NOW(3)
     WHERE Id = p_PersonalIdentityId;

    INSERT INTO audit_log (ActorType, ActorId, Action, EntityType, EntityId, NewValues, CreatedAt)
    VALUES ('MEMBER', p_PersonalIdentityId, 'BC_CREATED', 'board_contribution', p_NewBcId,
            JSON_OBJECT('ReferredByBcId', p_ReferredByBcId,          -- [AUDIT] detail added
                        'PaymentMethod', p_PaymentMethod,
                        'ContributionAmount', v_Contribution),
            NOW(3));

    COMMIT;
END$$

-- -----------------------------------------------------------------------------
-- 5.3 sp_AdvanceBoardLevel
-- Advances a BC to the next level and writes a CALCULATED payout_ledger row.
--   Gross  = fn_GetPayoutAmount(new level)
--   Fee    = 5000.00 at L9 only
--   L2     = 1250.00 ONLY IF HasReferred = 1; otherwise no payout row.
-- The minimum-partner check (fn_GetMinPartnersForLevel) is NOT enforced here,
-- matching the PRD body; the Phase 4 engine checks it before calling, and the
-- Phase 5 admin force-advance bypasses it with a mandatory reason.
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

    -- L2 referral bonus only if HasReferred
    IF p_NewLevel = 'L2' AND v_HasReferred = 1 THEN
        SET v_IsReferral = 1;
    ELSEIF p_NewLevel = 'L2' AND v_HasReferred = 0 THEN
        SET v_Gross = 0; SET v_Net = 0;   -- no bonus
    END IF;

    UPDATE board_contribution
       SET CurrentLevel = p_NewLevel,
           BoardName    = fn_GetBoardName(p_NewLevel),
           UpdatedAt    = NOW(3)
     WHERE Id = p_BcId;

    IF v_Gross > 0 THEN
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
        END IF;
    END IF;

    INSERT INTO audit_log (ActorType, Action, EntityType, EntityId, OldValues, NewValues, CreatedAt)
    VALUES ('SYSTEM', 'LEVEL_ADVANCED', 'board_contribution', p_BcId,
            JSON_OBJECT('Level', v_OldLevel),
            JSON_OBJECT('Level', p_NewLevel,
                        'PayoutLedgerId', v_PayoutId,               -- [AUDIT] detail added
                        'GrossAmount', v_Gross, 'ReinsertionFee', v_Fee, 'NetAmount', v_Net,
                        'IsReferralBonus', v_IsReferral),
            NOW(3));

    COMMIT;
END$$

-- -----------------------------------------------------------------------------
-- 5.4 sp_ProcessReinsertion
-- Called when a BC reaches L9 and payout is finalised:
--   old BC -> REINSERTED; new BC at L1 / Bronze-3, CycleNumber = old + 1,
--   HasReferred preserved; contribution_payment REINSERTION_CREDIT;
--   reinsertion_log; wallet credited NET 370000.00 (375000 gross − 5000 fee).
-- -----------------------------------------------------------------------------
CREATE PROCEDURE sp_ProcessReinsertion(
    IN  p_OldBcId BIGINT UNSIGNED,
    OUT p_NewBcId BIGINT UNSIGNED
)
MODIFIES SQL DATA
BEGIN
    DECLARE v_PiId        BIGINT UNSIGNED DEFAULT NULL;
    DECLARE v_Cycle       INT UNSIGNED;
    DECLARE v_HasReferred TINYINT;
    DECLARE v_Level       VARCHAR(5);
    DECLARE v_Status      VARCHAR(20);
    DECLARE v_NewUuid     CHAR(36);
    DECLARE v_RefCode     VARCHAR(20);
    DECLARE v_Gross       DECIMAL(15,2);
    DECLARE v_Fee         DECIMAL(15,2) DEFAULT 5000.00;     -- PRD reinsertion fee
    DECLARE v_Net         DECIMAL(15,2);

    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN ROLLBACK; RESIGNAL; END;

    START TRANSACTION;

    SELECT PersonalIdentityId, CycleNumber, HasReferred, CurrentLevel, Status
      INTO v_PiId, v_Cycle, v_HasReferred, v_Level, v_Status
      FROM board_contribution
     WHERE Id = p_OldBcId AND DeletedAt IS NULL
       FOR UPDATE;

    -- [GUARD] must exist, be at L9, and not already reinserted (replay-safe)
    IF v_PiId IS NULL THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Board contribution not found';
    END IF;
    IF v_Level <> 'L9' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Reinsertion requires CurrentLevel = L9';
    END IF;
    IF v_Status <> 'ACTIVE' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Board contribution already reinserted or not ACTIVE';
    END IF;

    SET v_Gross = fn_GetPayoutAmount('L9');                  -- 375000.00
    SET v_Net   = v_Gross - v_Fee;                           -- 370000.00

    -- Mark old BC
    UPDATE board_contribution
       SET Status = 'REINSERTED', UpdatedAt = NOW(3)
     WHERE Id = p_OldBcId;

    -- Create new BC
    SET v_NewUuid = UUID();
    SET v_RefCode = UPPER(SUBSTRING(REPLACE(UUID(),'-',''),1,10));

    INSERT INTO board_contribution (
        Uuid, PersonalIdentityId, ReferralCode, CycleNumber,
        CurrentLevel, BoardName, ContributionAmount, ContributionStatus,
        Status, HasReferred, ReinsertedFromBcId, CreatedAt, UpdatedAt
    ) VALUES (
        v_NewUuid, v_PiId, v_RefCode, v_Cycle + 1,
        'L1', fn_GetBoardName('L1'), 5000.00, 'CREDITED',
        'ACTIVE', v_HasReferred, p_OldBcId, NOW(3), NOW(3)
    );

    SET p_NewBcId = LAST_INSERT_ID();

    -- Payment record (reinsertion credit)
    INSERT INTO contribution_payment (
        Uuid, BoardContributionId, PersonalIdentityId, Amount,
        PaymentMethod, Status, ConfirmedAt, CreatedAt
    ) VALUES (
        UUID(), p_NewBcId, v_PiId, 5000.00,
        'REINSERTION_CREDIT', 'CONFIRMED', NOW(3), NOW(3)
    );

    -- Reinsertion log
    INSERT INTO reinsertion_log (
        OldBcId, NewBcId, PersonalIdentityId, FeeAmount, CycleNumber,
        GrossPayout, NetPayout, CreatedAt
    ) VALUES (
        p_OldBcId, p_NewBcId, v_PiId, v_Fee, v_Cycle + 1,
        v_Gross, v_Net, NOW(3)
    );

    -- Credit net payout to wallet
    UPDATE personal_identity
       SET WalletBalance       = WalletBalance + v_Net,
           TotalPayoutReceived = TotalPayoutReceived + v_Net,
           UpdatedAt           = NOW(3)
     WHERE Id = v_PiId;

    INSERT INTO wallet_transaction (
        Uuid, PersonalIdentityId, Type, Amount, BalanceAfter, RelatedBcId, Description, CreatedAt
    ) SELECT
        UUID(), v_PiId, 'PAYOUT_CREDIT', v_Net, WalletBalance, p_OldBcId,
        'Platinum-1 net payout after reinsertion fee', NOW(3)
      FROM personal_identity WHERE Id = v_PiId;

    INSERT INTO audit_log (ActorType, Action, EntityType, EntityId, NewValues, CreatedAt)
    VALUES ('SYSTEM', 'REINSERTION_COMPLETED', 'board_contribution', p_OldBcId,
            JSON_OBJECT('NewBcId', p_NewBcId, 'Cycle', v_Cycle + 1,
                        'GrossPayout', v_Gross, 'FeeAmount', v_Fee, 'NetPayout', v_Net),  -- [AUDIT] amounts added
            NOW(3));

    COMMIT;
END$$

-- -----------------------------------------------------------------------------
-- 5.5 sp_RecordPayoutPaid
-- Marks a READY payout_ledger row PAID and credits the member wallet.
-- Rejects anything not READY (replay of an already-PAID row fails).
-- -----------------------------------------------------------------------------
CREATE PROCEDURE sp_RecordPayoutPaid(
    IN p_PayoutLedgerId   BIGINT UNSIGNED,
    IN p_PaymentReference VARCHAR(100)
)
MODIFIES SQL DATA
BEGIN
    DECLARE v_PiId BIGINT UNSIGNED DEFAULT NULL;
    DECLARE v_Net  DECIMAL(15,2);
    DECLARE v_BcId BIGINT UNSIGNED;

    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN ROLLBACK; RESIGNAL; END;

    START TRANSACTION;

    SELECT PersonalIdentityId, NetAmount, BoardContributionId
      INTO v_PiId, v_Net, v_BcId
      FROM payout_ledger
     WHERE Id = p_PayoutLedgerId AND Status = 'READY'
       FOR UPDATE;

    IF v_PiId IS NULL THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Payout not in READY status';
    END IF;

    UPDATE payout_ledger
       SET Status = 'PAID', PaidAt = NOW(3), PaymentReference = p_PaymentReference, UpdatedAt = NOW(3)
     WHERE Id = p_PayoutLedgerId;

    UPDATE personal_identity
       SET WalletBalance       = WalletBalance + v_Net,
           TotalPayoutReceived = TotalPayoutReceived + v_Net,
           UpdatedAt           = NOW(3)
     WHERE Id = v_PiId;

    INSERT INTO wallet_transaction (
        Uuid, PersonalIdentityId, Type, Amount, BalanceAfter,
        RelatedPayoutId, RelatedBcId, Description, CreatedAt
    ) SELECT
        UUID(), v_PiId, 'PAYOUT_CREDIT', v_Net, pi.WalletBalance,
        p_PayoutLedgerId, v_BcId, CONCAT('Payout level ', pl.Level), NOW(3)
      FROM personal_identity pi, payout_ledger pl
     WHERE pi.Id = v_PiId AND pl.Id = p_PayoutLedgerId;

    -- [AUDIT] PRD body had no audit row
    INSERT INTO audit_log (ActorType, Action, EntityType, EntityId, OldValues, NewValues, CreatedAt)
    VALUES ('SYSTEM', 'PAYOUT_PAID', 'payout_ledger', p_PayoutLedgerId,
            JSON_OBJECT('Status', 'READY'),
            JSON_OBJECT('Status', 'PAID', 'NetAmount', v_Net, 'PaymentReference', p_PaymentReference),
            NOW(3));

    COMMIT;
END$$

-- -----------------------------------------------------------------------------
-- 5.6 sp_PlaceInMatrix  — DOCUMENTED STUB (per PRD "Simplified")
-- Records the chosen upline and updates child pointers (left first, then
-- right). If the upline is full it signals so the caller supplies a deeper
-- spill-over target. p_PreferredUplineBcId = NULL is a no-op (root /
-- spill-over search is application-side). MatrixId / PositionInMatrix /
-- TotalPartnersUnder maintenance is Phase 3 (placement algorithm).
-- -----------------------------------------------------------------------------
CREATE PROCEDURE sp_PlaceInMatrix(
    IN p_NewBcId              BIGINT UNSIGNED,
    IN p_PreferredUplineBcId  BIGINT UNSIGNED   -- may be NULL
)
MODIFIES SQL DATA
BEGIN
    -- Simplified: application layer typically walks the tree.
    -- This procedure records the chosen upline and updates child pointers.
    DECLARE v_Left        BIGINT UNSIGNED;
    DECLARE v_Right       BIGINT UNSIGNED;
    DECLARE v_UplineFound BIGINT UNSIGNED DEFAULT NULL;
    DECLARE v_NewFound    BIGINT UNSIGNED DEFAULT NULL;
    DECLARE v_NewUpline   BIGINT UNSIGNED DEFAULT NULL;
    DECLARE v_Side        VARCHAR(5) DEFAULT NULL;

    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN ROLLBACK; RESIGNAL; END;

    START TRANSACTION;

    IF p_PreferredUplineBcId IS NOT NULL THEN
        -- [GUARD] new BC must exist and not already be placed; no self-placement
        SELECT Id, UplineBcId INTO v_NewFound, v_NewUpline
          FROM board_contribution WHERE Id = p_NewBcId AND DeletedAt IS NULL FOR UPDATE;
        IF v_NewFound IS NULL THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Board contribution not found';
        END IF;
        IF v_NewUpline IS NOT NULL THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Board contribution already placed';
        END IF;
        IF p_NewBcId = p_PreferredUplineBcId THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cannot place a board contribution under itself';
        END IF;

        SELECT Id, LeftChildBcId, RightChildBcId INTO v_UplineFound, v_Left, v_Right
          FROM board_contribution WHERE Id = p_PreferredUplineBcId AND DeletedAt IS NULL FOR UPDATE;
        IF v_UplineFound IS NULL THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Upline board contribution not found';
        END IF;

        IF v_Left IS NULL THEN
            UPDATE board_contribution SET LeftChildBcId = p_NewBcId, UpdatedAt = NOW(3)
             WHERE Id = p_PreferredUplineBcId;
            UPDATE board_contribution SET UplineBcId = p_PreferredUplineBcId, UpdatedAt = NOW(3)
             WHERE Id = p_NewBcId;
            SET v_Side = 'LEFT';
        ELSEIF v_Right IS NULL THEN
            UPDATE board_contribution SET RightChildBcId = p_NewBcId, UpdatedAt = NOW(3)
             WHERE Id = p_PreferredUplineBcId;
            UPDATE board_contribution SET UplineBcId = p_PreferredUplineBcId, UpdatedAt = NOW(3)
             WHERE Id = p_NewBcId;
            SET v_Side = 'RIGHT';
        ELSE
            -- Spill-over: application must supply a deeper open slot
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Upline full - supply spill-over target';
        END IF;

        -- [AUDIT] PRD body had no audit row
        INSERT INTO audit_log (ActorType, Action, EntityType, EntityId, NewValues, CreatedAt)
        VALUES ('SYSTEM', 'BC_PLACED', 'board_contribution', p_NewBcId,
                JSON_OBJECT('UplineBcId', p_PreferredUplineBcId, 'Side', v_Side), NOW(3));
    END IF;

    COMMIT;
END$$

-- -----------------------------------------------------------------------------
-- 5.7 sp_AllocateSurplusToRiskFund
-- Moves an amount of free surplus into the Risk Management Fund (INFLOW,
-- SURPLUS_ALLOCATION) and maintains the running BalanceAfter.
-- -----------------------------------------------------------------------------
CREATE PROCEDURE sp_AllocateSurplusToRiskFund(
    IN p_Amount      DECIMAL(15,2),
    IN p_Description VARCHAR(255)
)
MODIFIES SQL DATA
BEGIN
    DECLARE v_Bal   DECIMAL(15,2) DEFAULT 0.00;
    DECLARE v_NewId BIGINT UNSIGNED;

    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN ROLLBACK; RESIGNAL; END;

    -- [GUARD] amount must be positive
    IF p_Amount IS NULL OR p_Amount <= 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Allocation amount must be greater than zero';
    END IF;

    START TRANSACTION;

    -- Lock the latest ledger row so concurrent allocations serialise on BalanceAfter.
    SET v_Bal = COALESCE(
        (SELECT BalanceAfter FROM risk_fund_ledger ORDER BY Id DESC LIMIT 1 FOR UPDATE),
        0.00);

    INSERT INTO risk_fund_ledger (
        Uuid, Type, Category, Amount, BalanceAfter, Description, CreatedAt
    ) VALUES (
        UUID(), 'INFLOW', 'SURPLUS_ALLOCATION', p_Amount,
        v_Bal + p_Amount, p_Description, NOW(3)
    );
    SET v_NewId = LAST_INSERT_ID();

    -- [AUDIT] PRD body had no audit row
    INSERT INTO audit_log (ActorType, Action, EntityType, EntityId, NewValues, CreatedAt)
    VALUES ('SYSTEM', 'RISK_FUND_ALLOCATED', 'risk_fund_ledger', v_NewId,
            JSON_OBJECT('Amount', p_Amount, 'BalanceAfter', v_Bal + p_Amount), NOW(3));

    COMMIT;
END$$

DELIMITER ;
