-- =============================================================================
-- 0008 · wallet_transaction
-- PRD §2 "TABLE wallet_transaction" — all movements in a member's wallet.
-- Amount is signed: + credit, − debit. Index per PRD §6: idx_wt_pi.
-- =============================================================================

CREATE TABLE wallet_transaction (
    Id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    Uuid                CHAR(36)        NOT NULL,
    PersonalIdentityId  BIGINT UNSIGNED NOT NULL,
    Type                VARCHAR(30)     NOT NULL,
    Amount              DECIMAL(15,2)   NOT NULL,
    BalanceAfter        DECIMAL(15,2)   NOT NULL,
    Reference           VARCHAR(100)    NULL DEFAULT NULL,
    RelatedPayoutId     BIGINT UNSIGNED NULL DEFAULT NULL,
    RelatedBcId         BIGINT UNSIGNED NULL DEFAULT NULL,
    Description         VARCHAR(255)    NULL DEFAULT NULL,
    CreatedAt           DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3),

    PRIMARY KEY (Id),
    UNIQUE KEY uq_wt_uuid (Uuid),
    KEY idx_wt_pi        (PersonalIdentityId),
    KEY idx_wt_payout    (RelatedPayoutId),
    KEY idx_wt_bc        (RelatedBcId),

    CONSTRAINT fk_wt_pi     FOREIGN KEY (PersonalIdentityId) REFERENCES personal_identity (Id),
    CONSTRAINT fk_wt_payout FOREIGN KEY (RelatedPayoutId)    REFERENCES payout_ledger (Id),
    CONSTRAINT fk_wt_bc     FOREIGN KEY (RelatedBcId)        REFERENCES board_contribution (Id),

    CONSTRAINT ck_wt_type CHECK (Type IN ('PAYOUT_CREDIT','WITHDRAWAL','BENEFIT_DEBIT','ADJUSTMENT')),
    CONSTRAINT ck_wt_sign CHECK (
        (Type = 'PAYOUT_CREDIT' AND Amount > 0) OR
        (Type IN ('WITHDRAWAL','BENEFIT_DEBIT') AND Amount < 0) OR
        (Type = 'ADJUSTMENT' AND Amount <> 0)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC;
