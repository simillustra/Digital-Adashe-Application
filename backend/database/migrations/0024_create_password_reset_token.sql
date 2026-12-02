-- =============================================================================
-- 0024 · password_reset_token                                (Phase 2, additive)
-- PRD: "single-use-token-from-email". Only the SHA-256 hash is stored.
-- Issuing a new token invalidates earlier unused ones (InvalidatedAt).
-- =============================================================================

CREATE TABLE password_reset_token (
    Id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    PersonalIdentityId  BIGINT UNSIGNED NOT NULL,
    TokenHash           CHAR(64)        NOT NULL,
    ExpiresAt           DATETIME(3)     NOT NULL,
    UsedAt              DATETIME(3)     NULL DEFAULT NULL,
    InvalidatedAt       DATETIME(3)     NULL DEFAULT NULL,
    RequestIp           VARCHAR(45)     NULL DEFAULT NULL,
    CreatedAt           DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3),

    PRIMARY KEY (Id),
    UNIQUE KEY uq_prt_hash (TokenHash),
    KEY idx_prt_pi (PersonalIdentityId),

    CONSTRAINT fk_prt_pi FOREIGN KEY (PersonalIdentityId) REFERENCES personal_identity (Id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC;
