-- =============================================================================
-- 0031 · Phase 5 (RBAC) support                                      (additive)
--
-- 1. admin_user.MustChangePassword
--    Admin Web PRD §2.3: "Reset password for a staff member (forces change on
--    next login)". Set for invited staff and after an admin password reset.
--
-- 2. admin_refresh_token
--    Non-negotiable "JWT access ~15m + refresh ~30d (rotate on use)" now applies
--    to staff too. Same design as refresh_token (0023): SHA-256 hash only,
--    single use, a reused token revokes the whole admin_session.
--
-- 3. risk_claim.Notes
--    Detailed Endpoints PRD §8: PATCH /admin/risk-claims/{id} carries "Notes"
--    ("Verified hardship — approved by committee"); the schema had no column
--    to keep them (benefit_claim already has Notes).
--
-- 4. Indexes for the admin list filters (audit log by date+action, payouts by
--    status+level).
-- =============================================================================

ALTER TABLE admin_user
    ADD COLUMN MustChangePassword TINYINT(1) NOT NULL DEFAULT 0 AFTER IsActive,
    ADD CONSTRAINT ck_au_mustchange CHECK (MustChangePassword IN (0,1));

CREATE TABLE admin_refresh_token (
    Id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    AdminSessionId  BIGINT UNSIGNED NOT NULL,
    TokenHash       CHAR(64)        NOT NULL,      -- hex SHA-256 of the token
    ExpiresAt       DATETIME(3)     NOT NULL,
    UsedAt          DATETIME(3)     NULL DEFAULT NULL,
    ReplacedById    BIGINT UNSIGNED NULL DEFAULT NULL,
    CreatedAt       DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3),

    PRIMARY KEY (Id),
    UNIQUE KEY uq_art_hash (TokenHash),
    KEY idx_art_session (AdminSessionId),
    KEY idx_art_replaced_by (ReplacedById),

    CONSTRAINT fk_art_session     FOREIGN KEY (AdminSessionId) REFERENCES admin_session (Id),
    CONSTRAINT fk_art_replaced_by FOREIGN KEY (ReplacedById)   REFERENCES admin_refresh_token (Id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC;

ALTER TABLE risk_claim
    ADD COLUMN Notes VARCHAR(255) NULL DEFAULT NULL AFTER Description;

ALTER TABLE audit_log
    ADD KEY idx_audit_action_created (Action, CreatedAt);

ALTER TABLE payout_ledger
    ADD KEY idx_pl_status_level (Status, Level);
