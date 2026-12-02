-- =============================================================================
-- 0013 · benefit_claim
-- PRD §2 "TABLE benefit_claim" — member requests for a published benefit.
-- =============================================================================

CREATE TABLE benefit_claim (
    Id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    Uuid                CHAR(36)        NOT NULL,
    PersonalIdentityId  BIGINT UNSIGNED NOT NULL,
    BenefitItemId       BIGINT UNSIGNED NOT NULL,
    Quantity            INT UNSIGNED    NOT NULL DEFAULT 1,
    Status              VARCHAR(20)     NOT NULL DEFAULT 'SUBMITTED',
    Notes               VARCHAR(255)    NULL DEFAULT NULL,
    ProcessedBy         BIGINT UNSIGNED NULL DEFAULT NULL,       -- admin_user.Id
    ProcessedAt         DATETIME(3)     NULL DEFAULT NULL,
    CreatedAt           DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3),

    PRIMARY KEY (Id),
    UNIQUE KEY uq_bcl_uuid (Uuid),
    KEY idx_bcl_pi           (PersonalIdentityId),
    KEY idx_bcl_item         (BenefitItemId),
    KEY idx_bcl_status       (Status),
    KEY idx_bcl_processed_by (ProcessedBy),

    CONSTRAINT fk_bcl_pi           FOREIGN KEY (PersonalIdentityId) REFERENCES personal_identity (Id),
    CONSTRAINT fk_bcl_item         FOREIGN KEY (BenefitItemId)      REFERENCES benefit_item (Id),
    CONSTRAINT fk_bcl_processed_by FOREIGN KEY (ProcessedBy)        REFERENCES admin_user (Id),

    CONSTRAINT ck_bcl_status   CHECK (Status IN ('SUBMITTED','APPROVED','FULFILLED','REJECTED')),
    CONSTRAINT ck_bcl_quantity CHECK (Quantity >= 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC;
