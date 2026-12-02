-- =============================================================================
-- 0005 · payout_ledger
-- PRD §2 "TABLE payout_ledger" — immutable record of every payout calculation
-- and disbursement. Indexes per PRD §6: idx_pl_bc, idx_pl_pi, idx_pl_status.
-- Integrity guards (CHECK): NetAmount = GrossAmount - ReinsertionFee, and a
-- non-zero ReinsertionFee is only allowed at L9 (PRD: "5000 only at L9").
-- =============================================================================

CREATE TABLE payout_ledger (
    Id                   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    Uuid                 CHAR(36)        NOT NULL,
    BoardContributionId  BIGINT UNSIGNED NOT NULL,
    PersonalIdentityId   BIGINT UNSIGNED NOT NULL,
    Level                VARCHAR(5)      NOT NULL,
    BoardName            VARCHAR(20)     NOT NULL,
    GrossAmount          DECIMAL(15,2)   NOT NULL,
    ReinsertionFee       DECIMAL(15,2)   NOT NULL DEFAULT 0.00,
    NetAmount            DECIMAL(15,2)   NOT NULL,
    IsReferralBonus      TINYINT(1)      NOT NULL DEFAULT 0,
    Status               VARCHAR(30)     NOT NULL DEFAULT 'CALCULATED',
    PaidAt               DATETIME(3)     NULL DEFAULT NULL,
    PaymentReference     VARCHAR(100)    NULL DEFAULT NULL,
    CreatedAt            DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    UpdatedAt            DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),

    PRIMARY KEY (Id),
    UNIQUE KEY uq_pl_uuid (Uuid),
    KEY idx_pl_bc     (BoardContributionId),
    KEY idx_pl_pi     (PersonalIdentityId),
    KEY idx_pl_status (Status),

    CONSTRAINT fk_pl_bc FOREIGN KEY (BoardContributionId) REFERENCES board_contribution (Id),
    CONSTRAINT fk_pl_pi FOREIGN KEY (PersonalIdentityId)  REFERENCES personal_identity (Id),

    CONSTRAINT ck_pl_level   CHECK (Level IN ('L2','L3','L4','L5','L6','L7','L8','L9')),
    CONSTRAINT ck_pl_status  CHECK (Status IN ('CALCULATED','READY','PAID','FAILED')),
    CONSTRAINT ck_pl_amounts CHECK (GrossAmount >= 0 AND ReinsertionFee >= 0
                                    AND NetAmount = GrossAmount - ReinsertionFee),
    CONSTRAINT ck_pl_fee_l9  CHECK (ReinsertionFee = 0.00 OR Level = 'L9'),
    CONSTRAINT ck_pl_flag    CHECK (IsReferralBonus IN (0,1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC;
