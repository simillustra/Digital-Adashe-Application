-- =============================================================================
-- 0011 · risk_fund_ledger
-- PRD §2 "TABLE risk_fund_ledger" — dedicated Risk Management Fund movements.
-- Amount is stored positive; direction is given by Type (INFLOW / OUTFLOW),
-- consistent with v_risk_fund_balance which SUMs Amount per Type.
-- =============================================================================

CREATE TABLE risk_fund_ledger (
    Id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    Uuid            CHAR(36)        NOT NULL,
    Type            VARCHAR(30)     NOT NULL,
    Category        VARCHAR(50)     NOT NULL,
    Amount          DECIMAL(15,2)   NOT NULL,
    BalanceAfter    DECIMAL(15,2)   NOT NULL,
    RelatedClaimId  BIGINT UNSIGNED NULL DEFAULT NULL,
    Description     VARCHAR(255)    NULL DEFAULT NULL,
    ApprovedBy      BIGINT UNSIGNED NULL DEFAULT NULL,           -- admin_user.Id
    CreatedAt       DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3),

    PRIMARY KEY (Id),
    UNIQUE KEY uq_rfl_uuid (Uuid),
    KEY idx_rfl_type        (Type),
    KEY idx_rfl_claim       (RelatedClaimId),
    KEY idx_rfl_approved_by (ApprovedBy),

    CONSTRAINT fk_rfl_claim       FOREIGN KEY (RelatedClaimId) REFERENCES risk_claim (Id),
    CONSTRAINT fk_rfl_approved_by FOREIGN KEY (ApprovedBy)     REFERENCES admin_user (Id),

    CONSTRAINT ck_rfl_type     CHECK (Type IN ('INFLOW','OUTFLOW')),
    CONSTRAINT ck_rfl_category CHECK (Category IN ('SURPLUS_ALLOCATION','MEMBER_DEFAULT','DEATH','FRAUD',
                                                   'LEGAL','SECURITY','DISASTER','INTEREST')),
    CONSTRAINT ck_rfl_amount   CHECK (Amount > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC;
