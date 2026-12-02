-- =============================================================================
-- 0012 · benefit_item
-- PRD §2 "TABLE benefit_item" — catalogue of surplus-funded benefits.
-- (PRD defines no Uuid column for this table.)
-- =============================================================================

CREATE TABLE benefit_item (
    Id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    Name           VARCHAR(150)    NOT NULL,
    Category       VARCHAR(50)     NOT NULL,
    Description    TEXT            NULL,
    UnitValue      DECIMAL(15,2)   NULL DEFAULT NULL,
    StockQuantity  INT             NULL DEFAULT NULL,
    IsActive       TINYINT(1)      NOT NULL DEFAULT 1,
    CreatedAt      DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    UpdatedAt      DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),

    PRIMARY KEY (Id),
    KEY idx_bi_category_active (Category, IsActive),

    CONSTRAINT ck_bi_category CHECK (Category IN ('FOOD','FMCG','ELECTRONICS','HEALTH','OTHER')),
    CONSTRAINT ck_bi_isactive CHECK (IsActive IN (0,1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC;
