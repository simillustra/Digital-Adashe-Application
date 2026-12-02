-- =============================================================================
-- 0002 · personal_identity
-- PRD §2 "TABLE personal_identity" — one real person: KYC, credentials,
-- bank details, cumulative summary.
-- Indexes per PRD §6: uq_pi_phone, uq_pi_govid, uq_pi_uuid, idx_pi_kyc
-- (Email is marked UQ in the PRD table; NULLs are allowed to repeat.)
-- =============================================================================

CREATE TABLE personal_identity (
    Id                   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    Uuid                 CHAR(36)        NOT NULL,
    FullName             VARCHAR(150)    NOT NULL,
    Phone                VARCHAR(20)     NOT NULL,
    Email                VARCHAR(150)    NULL DEFAULT NULL,
    GovIdType            VARCHAR(30)     NOT NULL,
    GovIdNumber          VARCHAR(50)     NOT NULL,
    DateOfBirth          DATE            NULL DEFAULT NULL,
    Gender               VARCHAR(10)     NULL DEFAULT NULL,
    Address              VARCHAR(255)    NULL DEFAULT NULL,
    StateOfResidence     VARCHAR(50)     NULL DEFAULT NULL,
    NextOfKinName        VARCHAR(150)    NULL DEFAULT NULL,
    NextOfKinPhone       VARCHAR(20)     NULL DEFAULT NULL,
    NextOfKinRelation    VARCHAR(50)     NULL DEFAULT NULL,
    BankName             VARCHAR(100)    NULL DEFAULT NULL,
    BankAccountNumber    VARCHAR(20)     NULL DEFAULT NULL,
    BankAccountName      VARCHAR(150)    NULL DEFAULT NULL,
    PasswordHash         VARCHAR(255)    NOT NULL,                 -- Argon2id hash (Phase 2)
    KycStatus            VARCHAR(20)     NOT NULL DEFAULT 'PENDING',
    KycVerifiedAt        DATETIME(3)     NULL DEFAULT NULL,
    KycVerifiedBy        BIGINT UNSIGNED NULL DEFAULT NULL,        -- admin_user.Id
    AccountStatus        VARCHAR(20)     NOT NULL DEFAULT 'ACTIVE',
    TotalContributed     DECIMAL(15,2)   NOT NULL DEFAULT 0.00,
    TotalPayoutReceived  DECIMAL(15,2)   NOT NULL DEFAULT 0.00,
    WalletBalance        DECIMAL(15,2)   NOT NULL DEFAULT 0.00,
    LastLoginAt          DATETIME(3)     NULL DEFAULT NULL,
    CreatedAt            DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    UpdatedAt            DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
    DeletedAt            DATETIME(3)     NULL DEFAULT NULL,

    PRIMARY KEY (Id),
    UNIQUE KEY uq_pi_uuid  (Uuid),
    UNIQUE KEY uq_pi_phone (Phone),
    UNIQUE KEY uq_pi_govid (GovIdNumber),
    UNIQUE KEY uq_pi_email (Email),
    KEY idx_pi_kyc (KycStatus),
    KEY idx_pi_kyc_verified_by (KycVerifiedBy),

    CONSTRAINT fk_pi_kyc_verified_by FOREIGN KEY (KycVerifiedBy) REFERENCES admin_user (Id),

    CONSTRAINT ck_pi_govidtype     CHECK (GovIdType IN ('NIN','Passport','DriversLicense')),
    CONSTRAINT ck_pi_gender        CHECK (Gender IS NULL OR Gender IN ('Male','Female','Other')),
    CONSTRAINT ck_pi_kycstatus     CHECK (KycStatus IN ('PENDING','VERIFIED','REJECTED')),
    CONSTRAINT ck_pi_accountstatus CHECK (AccountStatus IN ('ACTIVE','SUSPENDED','CLOSED')),
    CONSTRAINT ck_pi_totals_nonneg CHECK (TotalContributed >= 0 AND TotalPayoutReceived >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC;
