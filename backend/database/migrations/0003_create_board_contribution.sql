-- =============================================================================
-- 0003 · board_contribution
-- PRD §2 "TABLE board_contribution" — one participation instance in the board
-- system, linked to a Personal Identity.
-- Indexes per PRD §6: uq_bc_uuid, uq_bc_referral, idx_bc_pi, idx_bc_upline,
-- idx_bc_level_status, idx_bc_matrix.
-- NOTE: FK on MatrixId -> board_matrix is added in 0004 (circular reference:
-- board_matrix.RootBcId -> board_contribution).
-- =============================================================================

CREATE TABLE board_contribution (
    Id                      BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    Uuid                    CHAR(36)        NOT NULL,
    PersonalIdentityId      BIGINT UNSIGNED NOT NULL,
    ReferralCode            VARCHAR(20)     NOT NULL,
    ReferredByBcId          BIGINT UNSIGNED NULL DEFAULT NULL,
    CycleNumber             INT UNSIGNED    NOT NULL DEFAULT 1,
    CurrentLevel            VARCHAR(5)      NOT NULL DEFAULT 'L1',
    BoardName               VARCHAR(20)     NOT NULL DEFAULT 'Bronze-3',
    MatrixId                BIGINT UNSIGNED NULL DEFAULT NULL,
    UplineBcId              BIGINT UNSIGNED NULL DEFAULT NULL,
    LeftChildBcId           BIGINT UNSIGNED NULL DEFAULT NULL,
    RightChildBcId          BIGINT UNSIGNED NULL DEFAULT NULL,
    PositionInMatrix        INT UNSIGNED    NULL DEFAULT NULL,
    HasReferred             TINYINT(1)      NOT NULL DEFAULT 0,
    ReferralBonusPaid       TINYINT(1)      NOT NULL DEFAULT 0,
    ContributionAmount      DECIMAL(15,2)   NOT NULL DEFAULT 5000.00,
    ContributionStatus      VARCHAR(20)     NOT NULL DEFAULT 'PENDING',
    ContributionReceivedAt  DATETIME(3)     NULL DEFAULT NULL,
    Status                  VARCHAR(20)     NOT NULL DEFAULT 'PENDING_PAYMENT',
    ReinsertedFromBcId      BIGINT UNSIGNED NULL DEFAULT NULL,
    TotalPartnersUnder      INT UNSIGNED    NOT NULL DEFAULT 0,
    CreatedAt               DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    UpdatedAt               DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
    DeletedAt               DATETIME(3)     NULL DEFAULT NULL,

    PRIMARY KEY (Id),
    UNIQUE KEY uq_bc_uuid     (Uuid),
    UNIQUE KEY uq_bc_referral (ReferralCode),
    KEY idx_bc_pi            (PersonalIdentityId),
    KEY idx_bc_upline        (UplineBcId),
    KEY idx_bc_level_status  (CurrentLevel, Status),
    KEY idx_bc_matrix        (MatrixId),
    KEY idx_bc_referred_by   (ReferredByBcId),
    KEY idx_bc_left_child    (LeftChildBcId),
    KEY idx_bc_right_child   (RightChildBcId),
    KEY idx_bc_reinserted_from (ReinsertedFromBcId),

    CONSTRAINT fk_bc_pi              FOREIGN KEY (PersonalIdentityId) REFERENCES personal_identity (Id),
    CONSTRAINT fk_bc_referred_by     FOREIGN KEY (ReferredByBcId)     REFERENCES board_contribution (Id),
    CONSTRAINT fk_bc_upline          FOREIGN KEY (UplineBcId)         REFERENCES board_contribution (Id),
    CONSTRAINT fk_bc_left_child      FOREIGN KEY (LeftChildBcId)      REFERENCES board_contribution (Id),
    CONSTRAINT fk_bc_right_child     FOREIGN KEY (RightChildBcId)     REFERENCES board_contribution (Id),
    CONSTRAINT fk_bc_reinserted_from FOREIGN KEY (ReinsertedFromBcId) REFERENCES board_contribution (Id),

    CONSTRAINT ck_bc_level  CHECK (CurrentLevel IN ('L1','L2','L3','L4','L5','L6','L7','L8','L9')),
    CONSTRAINT ck_bc_board  CHECK (BoardName IN ('Bronze-3','Bronze-2','Bronze-1','Silver-2','Silver-1',
                                                 'Gold-2','Gold-1','Platinum-2','Platinum-1')),
    CONSTRAINT ck_bc_contribution_amount CHECK (ContributionAmount = 5000.00),   -- PRD: "Always 5000"
    CONSTRAINT ck_bc_contribution_status CHECK (ContributionStatus IN ('PENDING','RECEIVED','CREDITED')),
    CONSTRAINT ck_bc_status CHECK (Status IN ('PENDING_PAYMENT','ACTIVE','CYCLED_OUT','REINSERTED','SUSPENDED')),
    CONSTRAINT ck_bc_flags  CHECK (HasReferred IN (0,1) AND ReferralBonusPaid IN (0,1)),
    CONSTRAINT ck_bc_cycle  CHECK (CycleNumber >= 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC;
