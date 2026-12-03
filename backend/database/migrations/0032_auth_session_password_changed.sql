-- =============================================================================
-- 0032 · auth_session.RevokedReason += 'PASSWORD_CHANGED'   (Phase 7)
-- POST /api/v1/me/password ends every OTHER session of the member. The reasons allowed by 0022 cover logout,
-- reset, token reuse, account status and admin action, but not a self-service password change; admin_session
-- already uses 'PASSWORD_CHANGED' for the same event (0030). Widening a CHECK list is additive: every existing
-- row still satisfies it.
-- =============================================================================

ALTER TABLE auth_session DROP CHECK ck_as_reason;

ALTER TABLE auth_session
    ADD CONSTRAINT ck_as_reason CHECK (RevokedReason IS NULL OR RevokedReason IN
        ('LOGOUT','PASSWORD_RESET','PASSWORD_CHANGED','TOKEN_REUSE','ACCOUNT_STATUS','ADMIN'));
