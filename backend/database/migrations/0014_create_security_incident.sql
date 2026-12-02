-- =============================================================================
-- 0014 · security_incident
-- PRD §2 "TABLE security_incident" — incidents logged for the Security
-- Committee (Police / DSS / Civil Defence / NDLEA).
-- ReportedBy is marked FK in the PRD without naming the target table; it is
-- linked to admin_user here (incidents are logged by staff). See
-- database/PHASE1_NOTES.md "Open questions" — confirm before Phase 5.
-- =============================================================================

CREATE TABLE security_incident (
    Id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    Uuid         CHAR(36)        NOT NULL,
    Title        VARCHAR(200)    NOT NULL,
    Category     VARCHAR(50)     NOT NULL,
    Severity     VARCHAR(20)     NOT NULL DEFAULT 'MEDIUM',
    Description  TEXT            NOT NULL,
    Status       VARCHAR(20)     NOT NULL DEFAULT 'OPEN',
    ReportedBy   BIGINT UNSIGNED NULL DEFAULT NULL,
    AssignedTo   VARCHAR(100)    NULL DEFAULT NULL,             -- agency or officer
    ResolvedAt   DATETIME(3)     NULL DEFAULT NULL,
    CreatedAt    DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    UpdatedAt    DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),

    PRIMARY KEY (Id),
    UNIQUE KEY uq_si_uuid (Uuid),
    KEY idx_si_status      (Status),
    KEY idx_si_reported_by (ReportedBy),

    CONSTRAINT fk_si_reported_by FOREIGN KEY (ReportedBy) REFERENCES admin_user (Id),

    CONSTRAINT ck_si_category CHECK (Category IN ('PHYSICAL','CYBER','FRAUD','DRUG','OTHER')),
    CONSTRAINT ck_si_severity CHECK (Severity IN ('LOW','MEDIUM','HIGH','CRITICAL')),
    CONSTRAINT ck_si_status   CHECK (Status IN ('OPEN','INVESTIGATING','RESOLVED','CLOSED'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC;
