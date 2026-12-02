-- =============================================================================
-- 0016 · notification
-- PRD §2 "TABLE notification" — in-app / SMS / email / push notifications.
-- =============================================================================

CREATE TABLE notification (
    Id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    PersonalIdentityId  BIGINT UNSIGNED NOT NULL,
    Channel             VARCHAR(20)     NOT NULL,
    Title               VARCHAR(150)    NOT NULL,
    Body                TEXT            NOT NULL,
    IsRead              TINYINT(1)      NOT NULL DEFAULT 0,
    SentAt              DATETIME(3)     NULL DEFAULT NULL,
    CreatedAt           DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3),

    PRIMARY KEY (Id),
    KEY idx_nt_pi_read (PersonalIdentityId, IsRead),
    KEY idx_nt_unsent  (SentAt),

    CONSTRAINT fk_nt_pi FOREIGN KEY (PersonalIdentityId) REFERENCES personal_identity (Id),

    CONSTRAINT ck_nt_channel CHECK (Channel IN ('IN_APP','SMS','EMAIL','PUSH')),
    CONSTRAINT ck_nt_isread  CHECK (IsRead IN (0,1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC;
