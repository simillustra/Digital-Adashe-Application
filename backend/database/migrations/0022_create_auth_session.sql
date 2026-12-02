-- =============================================================================
-- 0022 · auth_session                                        (Phase 2, additive)
-- Not in the Database Schema PRD: infrastructure for PRD "JWT access 15 m +
-- refresh 30 d" with rotation. One row per login (device session).
-- Access tokens carry the session Uuid ("sid" claim); a revoked session makes
-- its access tokens fail immediately (logout, password reset, token reuse).
-- Member sessions only — admin sessions are Phase 5 (additive).
-- =============================================================================

CREATE TABLE auth_session (
    Id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    Uuid                CHAR(36)        NOT NULL,
    PersonalIdentityId  BIGINT UNSIGNED NOT NULL,
    IpAddress           VARCHAR(45)     NULL DEFAULT NULL,
    UserAgent           VARCHAR(255)    NULL DEFAULT NULL,
    LastUsedAt          DATETIME(3)     NULL DEFAULT NULL,
    RevokedAt           DATETIME(3)     NULL DEFAULT NULL,
    RevokedReason       VARCHAR(40)     NULL DEFAULT NULL,
    CreatedAt           DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3),

    PRIMARY KEY (Id),
    UNIQUE KEY uq_as_uuid (Uuid),
    KEY idx_as_pi_active (PersonalIdentityId, RevokedAt),

    CONSTRAINT fk_as_pi FOREIGN KEY (PersonalIdentityId) REFERENCES personal_identity (Id),

    CONSTRAINT ck_as_reason CHECK (RevokedReason IS NULL OR RevokedReason IN
        ('LOGOUT','PASSWORD_RESET','TOKEN_REUSE','ACCOUNT_STATUS','ADMIN'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC;
