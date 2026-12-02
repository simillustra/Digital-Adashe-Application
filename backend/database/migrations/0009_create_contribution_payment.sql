-- =============================================================================
-- 0009 · contribution_payment
-- PRD §2 "TABLE contribution_payment" — records the ₦5,000 payment that
-- activates a Board Contribution.
-- =============================================================================

CREATE TABLE contribution_payment (
    Id                   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    Uuid                 CHAR(36)        NOT NULL,
    BoardContributionId  BIGINT UNSIGNED NOT NULL,
    PersonalIdentityId   BIGINT UNSIGNED NOT NULL,
    Amount               DECIMAL(15,2)   NOT NULL DEFAULT 5000.00,
    PaymentMethod        VARCHAR(30)     NOT NULL,
    PaymentReference     VARCHAR(100)    NULL DEFAULT NULL,
    Status               VARCHAR(20)     NOT NULL DEFAULT 'PENDING',
    ConfirmedAt          DATETIME(3)     NULL DEFAULT NULL,
    ConfirmedBy          BIGINT UNSIGNED NULL DEFAULT NULL,      -- admin_user.Id
    CreatedAt            DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3),

    PRIMARY KEY (Id),
    UNIQUE KEY uq_cp_uuid (Uuid),
    KEY idx_cp_bc           (BoardContributionId),
    KEY idx_cp_pi           (PersonalIdentityId),
    KEY idx_cp_confirmed_by (ConfirmedBy),
    KEY idx_cp_status       (Status),

    CONSTRAINT fk_cp_bc           FOREIGN KEY (BoardContributionId) REFERENCES board_contribution (Id),
    CONSTRAINT fk_cp_pi           FOREIGN KEY (PersonalIdentityId)  REFERENCES personal_identity (Id),
    CONSTRAINT fk_cp_confirmed_by FOREIGN KEY (ConfirmedBy)         REFERENCES admin_user (Id),

    CONSTRAINT ck_cp_amount CHECK (Amount = 5000.00),
    CONSTRAINT ck_cp_method CHECK (PaymentMethod IN ('CASH','BANK_TRANSFER','REINSERTION_CREDIT')),
    CONSTRAINT ck_cp_status CHECK (Status IN ('PENDING','CONFIRMED','FAILED'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC;
