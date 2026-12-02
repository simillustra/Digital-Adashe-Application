-- =============================================================================
-- 0023 · refresh_token                                       (Phase 2, additive)
-- Opaque refresh tokens. Only the SHA-256 hash is stored, never the token.
-- Rotation: every use marks the row UsedAt and issues a new row in the same
-- session (ReplacedById). Presenting a used token again = reuse -> the whole
-- session is revoked (stolen-token detection).
-- =============================================================================

CREATE TABLE refresh_token (
    Id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    SessionId     BIGINT UNSIGNED NOT NULL,
    TokenHash     CHAR(64)        NOT NULL,      -- hex SHA-256 of the token
    ExpiresAt     DATETIME(3)     NOT NULL,
    UsedAt        DATETIME(3)     NULL DEFAULT NULL,
    ReplacedById  BIGINT UNSIGNED NULL DEFAULT NULL,
    CreatedAt     DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3),

    PRIMARY KEY (Id),
    UNIQUE KEY uq_rt_hash (TokenHash),
    KEY idx_rt_session (SessionId),
    KEY idx_rt_replaced_by (ReplacedById),

    CONSTRAINT fk_rt_session     FOREIGN KEY (SessionId)    REFERENCES auth_session (Id),
    CONSTRAINT fk_rt_replaced_by FOREIGN KEY (ReplacedById) REFERENCES refresh_token (Id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC;
