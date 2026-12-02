-- =============================================================================
-- 0025 · rate_limit                                          (Phase 2, additive)
-- Fixed-window counters for PRD REQ-SEC-03 (auth endpoints 10 req/min per IP;
-- general API 120 req/min per user). BucketKey is a SHA-256 of
-- "<scope>|<ip-or-user>", so no raw IP or phone number is stored.
-- Swappable for Redis later via RateLimiterInterface.
-- =============================================================================

CREATE TABLE rate_limit (
    BucketKey    CHAR(64)      NOT NULL,
    WindowStart  DATETIME      NOT NULL,
    Hits         INT UNSIGNED  NOT NULL DEFAULT 0,

    PRIMARY KEY (BucketKey),
    KEY idx_rl_window (WindowStart)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC;
