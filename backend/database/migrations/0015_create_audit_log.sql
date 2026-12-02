-- =============================================================================
-- 0015 · audit_log
-- PRD §2 "TABLE audit_log" — append-only log of every significant action
-- (financial, board, admin). Indexes per PRD §6: idx_audit_entity,
-- idx_audit_created.
-- ActorId is polymorphic (member / admin / system) so it carries no FK.
-- Append-only is enforced by triggers in 0021_audit_log_append_only.sql.
-- =============================================================================

CREATE TABLE audit_log (
    Id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    ActorType   VARCHAR(20)     NOT NULL,
    ActorId     BIGINT UNSIGNED NULL DEFAULT NULL,
    Action      VARCHAR(80)     NOT NULL,
    EntityType  VARCHAR(50)     NULL DEFAULT NULL,
    EntityId    BIGINT UNSIGNED NULL DEFAULT NULL,
    OldValues   JSON            NULL,
    NewValues   JSON            NULL,
    IpAddress   VARCHAR(45)     NULL DEFAULT NULL,
    UserAgent   VARCHAR(255)    NULL DEFAULT NULL,
    CreatedAt   DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3),

    PRIMARY KEY (Id),
    KEY idx_audit_entity  (EntityType, EntityId),
    KEY idx_audit_created (CreatedAt),
    KEY idx_audit_actor   (ActorType, ActorId),
    KEY idx_audit_action  (Action),

    CONSTRAINT ck_audit_actortype CHECK (ActorType IN ('MEMBER','ADMIN','SYSTEM'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC;
