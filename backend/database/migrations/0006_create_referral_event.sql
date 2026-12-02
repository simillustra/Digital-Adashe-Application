-- =============================================================================
-- 0006 · referral_event
-- PRD §2 "TABLE referral_event" — records every successful referral and bonus
-- payment. (PRD defines no Uuid column for this table.)
-- =============================================================================

CREATE TABLE referral_event (
    Id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    ReferrerBcId    BIGINT UNSIGNED NOT NULL,
    ReferredBcId    BIGINT UNSIGNED NOT NULL,
    BonusAmount     DECIMAL(15,2)   NOT NULL DEFAULT 1250.00,
    BonusPaid       TINYINT(1)      NOT NULL DEFAULT 0,
    PaidAt          DATETIME(3)     NULL DEFAULT NULL,
    PayoutLedgerId  BIGINT UNSIGNED NULL DEFAULT NULL,
    CreatedAt       DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3),

    PRIMARY KEY (Id),
    KEY idx_re_referrer (ReferrerBcId),
    KEY idx_re_referred (ReferredBcId),
    KEY idx_re_payout   (PayoutLedgerId),

    CONSTRAINT fk_re_referrer FOREIGN KEY (ReferrerBcId)   REFERENCES board_contribution (Id),
    CONSTRAINT fk_re_referred FOREIGN KEY (ReferredBcId)   REFERENCES board_contribution (Id),
    CONSTRAINT fk_re_payout   FOREIGN KEY (PayoutLedgerId) REFERENCES payout_ledger (Id),

    CONSTRAINT ck_re_flag CHECK (BonusPaid IN (0,1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC;
