-- =============================================================================
-- 0001 · admin_user
-- PRD: Digital_Adashe_Full_PRD_Database_Schema §2 "TABLE admin_user"
-- Staff and committee members with role-based access.
-- Created first because many tables reference it (KycVerifiedBy, ConfirmedBy …).
-- =============================================================================

CREATE TABLE admin_user (
    Id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    Uuid          CHAR(36)        NOT NULL,
    FullName      VARCHAR(150)    NOT NULL,
    Email         VARCHAR(150)    NOT NULL,
    Phone         VARCHAR(20)     NULL DEFAULT NULL,
    PasswordHash  VARCHAR(255)    NOT NULL,
    Role          VARCHAR(40)     NOT NULL,
    IsActive      TINYINT(1)      NOT NULL DEFAULT 1,
    LastLoginAt   DATETIME(3)     NULL DEFAULT NULL,
    CreatedAt     DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    UpdatedAt     DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),

    PRIMARY KEY (Id),
    UNIQUE KEY uq_au_uuid  (Uuid),
    UNIQUE KEY uq_au_email (Email),

    CONSTRAINT ck_au_role CHECK (Role IN (
        'SUPER_ADMIN','CEO','NETWORK_ADMIN','IDENTITY_OFFICER',
        'RISK_MANAGER','TREASURER','MEMBER_WELFARE'
    )),
    CONSTRAINT ck_au_isactive CHECK (IsActive IN (0,1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC;
