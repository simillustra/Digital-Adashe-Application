-- =============================================================================
-- 0007 · reinsertion_log
-- PRD §2 "TABLE reinsertion_log" — audit of every automatic reinsertion after
-- Platinum-1 (L9). Defaults: fee 5000, gross 375000, net 370000.
-- uq_rl_old_bc: one reinsertion per completed BC (replay protection).
-- =============================================================================

CREATE TABLE reinsertion_log (
    Id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    OldBcId             BIGINT UNSIGNED NOT NULL,
    NewBcId             BIGINT UNSIGNED NOT NULL,
    PersonalIdentityId  BIGINT UNSIGNED NOT NULL,
    FeeAmount           DECIMAL(15,2)   NOT NULL DEFAULT 5000.00,
    CycleNumber         INT UNSIGNED    NOT NULL,
    GrossPayout         DECIMAL(15,2)   NOT NULL DEFAULT 375000.00,
    NetPayout           DECIMAL(15,2)   NOT NULL DEFAULT 370000.00,
    CreatedAt           DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3),

    PRIMARY KEY (Id),
    UNIQUE KEY uq_rl_old_bc (OldBcId),
    UNIQUE KEY uq_rl_new_bc (NewBcId),
    KEY idx_rl_pi (PersonalIdentityId),

    CONSTRAINT fk_rl_old_bc FOREIGN KEY (OldBcId)            REFERENCES board_contribution (Id),
    CONSTRAINT fk_rl_new_bc FOREIGN KEY (NewBcId)            REFERENCES board_contribution (Id),
    CONSTRAINT fk_rl_pi     FOREIGN KEY (PersonalIdentityId) REFERENCES personal_identity (Id),

    CONSTRAINT ck_rl_net CHECK (NetPayout = GrossPayout - FeeAmount)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC;
