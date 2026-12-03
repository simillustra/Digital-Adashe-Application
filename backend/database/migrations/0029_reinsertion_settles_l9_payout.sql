-- =============================================================================
-- 0029 · sp_ProcessReinsertion settles the L9 payout_ledger row     (Phase 4)
--
-- Resolves PHASE1_NOTES Q1 ("possible L9 double credit"):
--   sp_AdvanceBoardLevel(…, 'L9') writes an L9 payout_ledger row
--   (gross 375000 / fee 5000 / net 370000, CALCULATED). The Phase 1 version of
--   sp_ProcessReinsertion credited the 370000 net to the wallet but left that
--   row CALCULATED, so a later batch-run + mark-paid would credit it AGAIN.
--
-- The PRD itself says sp_RecordPayoutPaid is "for non-L9 or after reinsertion
-- already handled" (Schema PRD §5.5), i.e. L9 is settled by reinsertion.
-- This version therefore:
--   * locks the BC's L9 payout_ledger row and requires it to exist with
--     NetAmount = 370000.00 (integrity check against fn_GetPayoutAmount);
--   * marks it PAID (PaymentReference 'REINSERTION') and links the wallet
--     credit to it (wallet_transaction.RelatedPayoutId);
--   * never credits twice: if the row is already PAID, the wallet is not
--     credited again (the reinsertion itself still completes).
-- Signature, amounts and every other effect are unchanged from Phase 1 / PRD §5.4.
-- (batch-run additionally never moves L9 rows to READY — see PHASE4_NOTES.)
-- =============================================================================

DROP PROCEDURE IF EXISTS sp_ProcessReinsertion;

DELIMITER $$

CREATE PROCEDURE sp_ProcessReinsertion(
    IN  p_OldBcId BIGINT UNSIGNED,
    OUT p_NewBcId BIGINT UNSIGNED
)
MODIFIES SQL DATA
BEGIN
    DECLARE v_PiId          BIGINT UNSIGNED DEFAULT NULL;
    DECLARE v_Cycle         INT UNSIGNED;
    DECLARE v_HasReferred   TINYINT;
    DECLARE v_Level         VARCHAR(5);
    DECLARE v_Status        VARCHAR(20);
    DECLARE v_NewUuid       CHAR(36);
    DECLARE v_RefCode       VARCHAR(20);
    DECLARE v_Gross         DECIMAL(15,2);
    DECLARE v_Fee           DECIMAL(15,2) DEFAULT 5000.00;     -- PRD reinsertion fee
    DECLARE v_Net           DECIMAL(15,2);
    DECLARE v_L9Id          BIGINT UNSIGNED DEFAULT NULL;
    DECLARE v_L9Status      VARCHAR(30);
    DECLARE v_L9Net         DECIMAL(15,2);
    DECLARE v_Credit        TINYINT DEFAULT 1;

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

    -- [Q1] The L9 ledger row written by sp_AdvanceBoardLevel is settled here.
    SELECT Id, Status, NetAmount INTO v_L9Id, v_L9Status, v_L9Net
      FROM payout_ledger
     WHERE BoardContributionId = p_OldBcId AND Level = 'L9'
     ORDER BY Id DESC LIMIT 1
       FOR UPDATE;
    IF v_L9Id IS NULL THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'L9 payout ledger row missing';
    END IF;
    IF v_L9Net <> v_Net THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'L9 payout ledger NetAmount does not equal 370000.00';
    END IF;
    IF v_L9Status = 'PAID' THEN
        SET v_Credit = 0;                                    -- already paid: never credit twice
    ELSE
        UPDATE payout_ledger
           SET Status = 'PAID', PaidAt = NOW(3), PaymentReference = 'REINSERTION', UpdatedAt = NOW(3)
         WHERE Id = v_L9Id;
    END IF;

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
        ContributionReceivedAt, Status, HasReferred, ReinsertedFromBcId, CreatedAt, UpdatedAt
    ) VALUES (
        v_NewUuid, v_PiId, v_RefCode, v_Cycle + 1,
        'L1', fn_GetBoardName('L1'), 5000.00, 'CREDITED',
        NOW(3), 'ACTIVE', v_HasReferred, p_OldBcId, NOW(3), NOW(3)
    );

    SET p_NewBcId = LAST_INSERT_ID();

    -- Payment record (reinsertion credit)
    INSERT INTO contribution_payment (
        Uuid, BoardContributionId, PersonalIdentityId, Amount,
        PaymentMethod, PaymentReference, Status, ConfirmedAt, CreatedAt
    ) VALUES (
        UUID(), p_NewBcId, v_PiId, 5000.00,
        'REINSERTION_CREDIT', CONCAT('REINSERTION-', v_NewUuid), 'CONFIRMED', NOW(3), NOW(3)
    );

    -- Reinsertion log
    INSERT INTO reinsertion_log (
        OldBcId, NewBcId, PersonalIdentityId, FeeAmount, CycleNumber,
        GrossPayout, NetPayout, CreatedAt
    ) VALUES (
        p_OldBcId, p_NewBcId, v_PiId, v_Fee, v_Cycle + 1,
        v_Gross, v_Net, NOW(3)
    );

    -- Credit net payout to wallet (once)
    IF v_Credit = 1 THEN
        UPDATE personal_identity
           SET WalletBalance       = WalletBalance + v_Net,
               TotalPayoutReceived = TotalPayoutReceived + v_Net,
               UpdatedAt           = NOW(3)
         WHERE Id = v_PiId;

        INSERT INTO wallet_transaction (
            Uuid, PersonalIdentityId, Type, Amount, BalanceAfter, RelatedPayoutId, RelatedBcId, Description, CreatedAt
        ) SELECT
            UUID(), v_PiId, 'PAYOUT_CREDIT', v_Net, WalletBalance, v_L9Id, p_OldBcId,
            'Platinum-1 net payout after reinsertion fee', NOW(3)
          FROM personal_identity WHERE Id = v_PiId;
    END IF;

    INSERT INTO audit_log (ActorType, Action, EntityType, EntityId, NewValues, CreatedAt)
    VALUES ('SYSTEM', 'REINSERTION_COMPLETED', 'board_contribution', p_OldBcId,
            JSON_OBJECT('NewBcId', p_NewBcId, 'Cycle', v_Cycle + 1,
                        'GrossPayout', v_Gross, 'FeeAmount', v_Fee, 'NetPayout', v_Net,
                        'PayoutLedgerId', v_L9Id, 'WalletCredited', v_Credit = 1),
            NOW(3));

    COMMIT;
END$$

DELIMITER ;
