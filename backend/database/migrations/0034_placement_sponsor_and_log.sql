-- =============================================================================
-- 0034 · Placement sponsor + placement_log  (Phase 3, Domain Rules addendum v1.0)
--
-- Domain Rules §4.2, §6 and §9 separate three roles that the Schema PRD keeps in
-- UplineBcId / ReferredByBcId:
--   ReferredByBcId        (exists, PRD) marketing referral: who gets HasReferred / the L2 bonus
--   PlacementParentBcId   (new)         tree parent after spillover. It IS the PRD's UplineBcId,
--                                       exposed under the Domain Rules name as a VIRTUAL generated
--                                       column so the two can never drift apart.
--   PlacementSponsorBcId  (new)         where the placement search started: the referrer (code
--                                       used) or the auto-assigned entry node (no code)
-- placement_log (Domain Rules §4.2 "audit_log + placement_log") is one row per placed BC.
-- uq_plog_bc makes a second placement of the same BC impossible at the database level.
--
-- PLACEMENT_ENTRY_BC_UUID (Domain Rules §4.2 "configured entry node"): 'AUTO' = the oldest
-- ACTIVE root BC; or the Uuid of an ACTIVE BC to start auto-assignment from.
-- Additive only: no existing column, amount or rule changes.
-- =============================================================================

ALTER TABLE board_contribution
    ADD COLUMN PlacementSponsorBcId BIGINT UNSIGNED NULL DEFAULT NULL AFTER ReferredByBcId,
    ADD COLUMN PlacementParentBcId  BIGINT UNSIGNED AS (UplineBcId) VIRTUAL AFTER UplineBcId,
    ADD KEY idx_bc_placement_sponsor (PlacementSponsorBcId),
    ADD CONSTRAINT fk_bc_placement_sponsor FOREIGN KEY (PlacementSponsorBcId) REFERENCES board_contribution (Id);

CREATE TABLE placement_log (
    Id                   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    BoardContributionId  BIGINT UNSIGNED NOT NULL,
    Mode                 VARCHAR(20)     NOT NULL,              -- REFERRAL | AUTO_ASSIGN | ROOT
    SponsorBcId          BIGINT UNSIGNED NULL DEFAULT NULL,
    ReferredByBcId       BIGINT UNSIGNED NULL DEFAULT NULL,
    PlacementParentBcId  BIGINT UNSIGNED NULL DEFAULT NULL,
    Side                 VARCHAR(5)      NULL DEFAULT NULL,     -- LEFT | RIGHT
    DepthBelowSponsor    INT UNSIGNED    NOT NULL DEFAULT 0,    -- 1 = direct child of the sponsor
    IsSpillover          TINYINT(1)      NOT NULL DEFAULT 0,
    CreatedAt            DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3),

    PRIMARY KEY (Id),
    UNIQUE KEY uq_plog_bc (BoardContributionId),
    KEY idx_plog_sponsor (SponsorBcId),
    KEY idx_plog_parent  (PlacementParentBcId),

    CONSTRAINT fk_plog_bc       FOREIGN KEY (BoardContributionId) REFERENCES board_contribution (Id),
    CONSTRAINT fk_plog_sponsor  FOREIGN KEY (SponsorBcId)         REFERENCES board_contribution (Id),
    CONSTRAINT fk_plog_referred FOREIGN KEY (ReferredByBcId)      REFERENCES board_contribution (Id),
    CONSTRAINT fk_plog_parent   FOREIGN KEY (PlacementParentBcId) REFERENCES board_contribution (Id),

    CONSTRAINT ck_plog_mode CHECK (Mode IN ('REFERRAL','AUTO_ASSIGN','ROOT')),
    CONSTRAINT ck_plog_side CHECK (Side IS NULL OR Side IN ('LEFT','RIGHT')),
    CONSTRAINT ck_plog_spill CHECK (IsSpillover IN (0,1)),
    CONSTRAINT ck_plog_shape CHECK ((Mode = 'ROOT' AND PlacementParentBcId IS NULL AND Side IS NULL)
                                 OR (Mode <> 'ROOT' AND PlacementParentBcId IS NOT NULL AND Side IS NOT NULL AND SponsorBcId IS NOT NULL)),
    CONSTRAINT ck_plog_referral CHECK ((Mode = 'REFERRAL') = (ReferredByBcId IS NOT NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC;

INSERT INTO system_setting (SettingKey, SettingValue, Description) VALUES
    ('PLACEMENT_ENTRY_BC_UUID', 'AUTO', 'Auto-assign entry node: AUTO = oldest ACTIVE root BC, or the Uuid of an ACTIVE BC')
ON DUPLICATE KEY UPDATE SettingKey = SettingKey;
