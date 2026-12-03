-- =============================================================================
-- 0027 · idempotency_key                                      (Phase 3, additive)
-- Detailed Endpoints PRD §1.1 / §4: "Idempotency-Key: <uuid> required on
-- money/board-creating POSTs"; "409 — Idempotency-Key already used".
-- Not in the Schema PRD. Keys are scoped per member. The first successful
-- response is stored and replayed for the same key + same request; the same
-- key with a different request -> 409. Rows are kept (no expiry) so a reused
-- key can never create a second Board Contribution.
-- =============================================================================

CREATE TABLE idempotency_key (
    Id                  BIGINT UNSIGNED   NOT NULL AUTO_INCREMENT,
    PersonalIdentityId  BIGINT UNSIGNED   NOT NULL,
    IdempotencyKey      CHAR(36)          NOT NULL,
    RequestMethod       VARCHAR(10)       NOT NULL,
    RequestPath         VARCHAR(190)      NOT NULL,
    RequestHash         CHAR(64)          NOT NULL,      -- SHA-256 of the normalised request
    ResponseStatus      SMALLINT UNSIGNED NULL DEFAULT NULL,
    ResponseBody        MEDIUMTEXT        NULL,          -- exact bytes (JSON type would re-order keys)
    ResourceUuid        CHAR(36)          NULL DEFAULT NULL,
    CreatedAt           DATETIME(3)       NOT NULL DEFAULT CURRENT_TIMESTAMP(3),

    PRIMARY KEY (Id),
    UNIQUE KEY uq_ik_pi_key (PersonalIdentityId, IdempotencyKey),

    CONSTRAINT fk_ik_pi FOREIGN KEY (PersonalIdentityId) REFERENCES personal_identity (Id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC;
