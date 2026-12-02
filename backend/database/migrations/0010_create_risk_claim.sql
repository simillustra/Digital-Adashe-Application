-- =============================================================================
-- 0010 · risk_claim
-- PRD §2 "TABLE risk_claim" — member or committee claims against the Risk
-- Management Fund. Created before risk_fund_ledger (which references it).
-- Category is free text in the PRD (no enumerated list) — no CHECK applied.
-- =============================================================================

CREATE TABLE risk_claim (
    Id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    Uuid                CHAR(36)        NOT NULL,
    PersonalIdentityId  BIGINT UNSIGNED NULL DEFAULT NULL,       -- NULL if committee-initiated
    Category            VARCHAR(50)     NOT NULL,
    AmountRequested     DECIMAL(15,2)   NOT NULL,
    AmountApproved      DECIMAL(15,2)   NULL DEFAULT NULL,
    Status              VARCHAR(20)     NOT NULL DEFAULT 'SUBMITTED',
    Description         TEXT            NULL,
    ReviewedBy          BIGINT UNSIGNED NULL DEFAULT NULL,       -- admin_user.Id
    ReviewedAt          DATETIME(3)     NULL DEFAULT NULL,
    CreatedAt           DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    UpdatedAt           DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),

    PRIMARY KEY (Id),
    UNIQUE KEY uq_rc_uuid (Uuid),
    KEY idx_rc_pi          (PersonalIdentityId),
    KEY idx_rc_status      (Status),
    KEY idx_rc_reviewed_by (ReviewedBy),

    CONSTRAINT fk_rc_pi          FOREIGN KEY (PersonalIdentityId) REFERENCES personal_identity (Id),
    CONSTRAINT fk_rc_reviewed_by FOREIGN KEY (ReviewedBy)         REFERENCES admin_user (Id),

    CONSTRAINT ck_rc_status  CHECK (Status IN ('SUBMITTED','UNDER_REVIEW','APPROVED','REJECTED','PAID')),
    CONSTRAINT ck_rc_amounts CHECK (AmountRequested > 0 AND (AmountApproved IS NULL OR AmountApproved >= 0))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC;
