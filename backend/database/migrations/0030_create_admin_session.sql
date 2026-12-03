-- =============================================================================
-- 0030 · admin_session                                        (Phase 4, additive)
-- Staff logins (admin_user). Admin access tokens carry this session's Uuid
-- ("sid"); a revoked session or a deactivated admin_user fails immediately.
-- No PRD defines admin login; Phase 4 needs "Super Admin minimum" on the
-- payout endpoints, so a minimal login exists now (PHASE4_NOTES §4).
-- Refresh/logout/invite flows for staff belong to Phase 5 (RBAC).
-- =============================================================================

CREATE TABLE admin_session (
    Id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    Uuid          CHAR(36)        NOT NULL,
    AdminUserId   BIGINT UNSIGNED NOT NULL,
    IpAddress     VARCHAR(45)     NULL DEFAULT NULL,
    UserAgent     VARCHAR(255)    NULL DEFAULT NULL,
    ExpiresAt     DATETIME(3)     NOT NULL,
    RevokedAt     DATETIME(3)     NULL DEFAULT NULL,
    RevokedReason VARCHAR(40)     NULL DEFAULT NULL,
    CreatedAt     DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3),

    PRIMARY KEY (Id),
    UNIQUE KEY uq_ads_uuid (Uuid),
    KEY idx_ads_admin (AdminUserId, RevokedAt),

    CONSTRAINT fk_ads_admin FOREIGN KEY (AdminUserId) REFERENCES admin_user (Id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC;
