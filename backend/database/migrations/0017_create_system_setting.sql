-- =============================================================================
-- 0017 · system_setting
-- PRD §2 "TABLE system_setting" — key-value configuration (payout amounts,
-- feature flags, thresholds). Seeded by seeds/0001_system_setting.sql.
-- =============================================================================

CREATE TABLE system_setting (
    Id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    SettingKey    VARCHAR(100)    NOT NULL,
    SettingValue  TEXT            NOT NULL,
    Description   VARCHAR(255)    NULL DEFAULT NULL,
    UpdatedBy     BIGINT UNSIGNED NULL DEFAULT NULL,             -- admin_user.Id
    UpdatedAt     DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),

    PRIMARY KEY (Id),
    UNIQUE KEY uq_ss_key (SettingKey),
    KEY idx_ss_updated_by (UpdatedBy),

    CONSTRAINT fk_ss_updated_by FOREIGN KEY (UpdatedBy) REFERENCES admin_user (Id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC;
