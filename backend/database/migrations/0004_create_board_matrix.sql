-- =============================================================================
-- 0004 · board_matrix
-- PRD §2 "TABLE board_matrix" — a single board instance
-- (Bronze 2x2, Silver 4x4, Gold 8x8, Platinum 16x16).
-- Also closes the circular FK board_contribution.MatrixId -> board_matrix.Id.
-- =============================================================================

CREATE TABLE board_matrix (
    Id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    Uuid            CHAR(36)        NOT NULL,
    BoardType       VARCHAR(20)     NOT NULL,
    MatrixSize      INT UNSIGNED    NOT NULL,
    RootBcId        BIGINT UNSIGNED NOT NULL,
    ParentMatrixId  BIGINT UNSIGNED NULL DEFAULT NULL,
    Status          VARCHAR(20)     NOT NULL DEFAULT 'OPEN',
    CompletedAt     DATETIME(3)     NULL DEFAULT NULL,
    CreatedAt       DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    UpdatedAt       DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),

    PRIMARY KEY (Id),
    UNIQUE KEY uq_bm_uuid (Uuid),
    KEY idx_bm_root   (RootBcId),
    KEY idx_bm_parent (ParentMatrixId),
    KEY idx_bm_status (Status),

    CONSTRAINT fk_bm_root   FOREIGN KEY (RootBcId)       REFERENCES board_contribution (Id),
    CONSTRAINT fk_bm_parent FOREIGN KEY (ParentMatrixId) REFERENCES board_matrix (Id),

    CONSTRAINT ck_bm_type   CHECK (BoardType IN ('Bronze','Silver','Gold','Platinum')),
    CONSTRAINT ck_bm_size   CHECK (MatrixSize IN (2,4,8,16)),
    CONSTRAINT ck_bm_status CHECK (Status IN ('OPEN','COMPLETED','SPLIT'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC;

ALTER TABLE board_contribution
    ADD CONSTRAINT fk_bc_matrix FOREIGN KEY (MatrixId) REFERENCES board_matrix (Id);
