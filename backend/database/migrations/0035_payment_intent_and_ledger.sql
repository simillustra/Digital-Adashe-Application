-- =============================================================================
-- 0035 · Pay-In gate (Phase 3B, Payments & Vouchers PRD v1.0 §3, §5, §6.1, §6.5)
--
--  payment_intent     PRD §6.1 verbatim, plus ExpiresAt (§3.3 "PENDING intents expire after a
--                     configurable TTL"), CheckoutUrl and FailureReason. One row per pay-in attempt.
--                     uq_pin_provider_ref: one provider reference = one intent, so a duplicate webhook can
--                     never match a second intent. uq_pin_idem: one intent per (member, IdempotencyKey).
--                     uq_pin_bc: a paid intent funds at most ONE Board Contribution.
--  ledger_entry       PRD §6.5 "unified ledger_entry table" (Id, Uuid, OwnerType, OwnerId, Direction, Amount,
--                     FeeAmount, NetAmount, Currency, TxnType, ReferenceType, ReferenceId, Narration,
--                     BalanceAfter, CreatedAt). uq_le_reference makes "credit exactly once" a database rule:
--                     a given intent can have one CONTRIBUTION_PAYIN, one FEE and one
--                     CONTRIBUTION_SETTLEMENT row, never two.
--  contribution_payment  PaymentMethod may now be CARD / USSD (provider channels; PRD §3.2 "card or transfer");
--                     PaymentIntentId links the row to the intent that paid it (unique).
--  system_setting     PRD §5 fee keys (values 0 until an admin sets them: the PRD gives only examples),
--                     the "fee absorbed by cooperative" flag (§3.1) and the intent TTL (§3.3, "e.g. 30–60 min").
--
-- Additive only. No existing amount, rule or column changes; ContributionAmount stays 5000.00.
-- =============================================================================

CREATE TABLE payment_intent (
    Id                   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    Uuid                 CHAR(36)        NOT NULL,
    PersonalIdentityId   BIGINT UNSIGNED NOT NULL,
    Purpose              VARCHAR(20)     NOT NULL,                  -- CONTRIBUTION | TOPUP | VOUCHER_FUND
    Provider             VARCHAR(30)     NOT NULL,                  -- paystack | flutterwave | ...
    Method               VARCHAR(20)     NOT NULL,                  -- card | bank_transfer | ussd
    Amount               DECIMAL(15,2)   NOT NULL,                  -- base (BaseContributionAmount 5000.00)
    FeeAmount            DECIMAL(15,2)   NOT NULL DEFAULT 0.00,     -- processing fee charged to the member
    TotalAmount          DECIMAL(15,2)   NOT NULL,                  -- what the provider must collect
    Currency             CHAR(3)         NOT NULL DEFAULT 'NGN',
    Status               VARCHAR(20)     NOT NULL DEFAULT 'PENDING',-- PENDING | SUCCESS | FAILED | EXPIRED | CANCELLED
    ProviderReference    VARCHAR(100)    NOT NULL,                  -- our reference, sent to the provider
    IdempotencyKey       CHAR(36)        NOT NULL,
    BoardContributionId  BIGINT UNSIGNED NULL DEFAULT NULL,         -- the BC this payment funded
    CheckoutUrl          VARCHAR(500)    NULL DEFAULT NULL,
    FailureReason        VARCHAR(255)    NULL DEFAULT NULL,
    MetadataJson         JSON            NULL,
    ExpiresAt            DATETIME(3)     NOT NULL,
    CreatedAt            DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    UpdatedAt            DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    CompletedAt          DATETIME(3)     NULL DEFAULT NULL,

    PRIMARY KEY (Id),
    UNIQUE KEY uq_pin_uuid         (Uuid),
    UNIQUE KEY uq_pin_provider_ref (Provider, ProviderReference),
    UNIQUE KEY uq_pin_idem         (PersonalIdentityId, IdempotencyKey),
    UNIQUE KEY uq_pin_bc           (BoardContributionId),
    KEY idx_pin_pi_status          (PersonalIdentityId, Status),
    KEY idx_pin_status_expires     (Status, ExpiresAt),

    CONSTRAINT fk_pin_pi FOREIGN KEY (PersonalIdentityId)  REFERENCES personal_identity (Id),
    CONSTRAINT fk_pin_bc FOREIGN KEY (BoardContributionId) REFERENCES board_contribution (Id),

    CONSTRAINT ck_pin_purpose CHECK (Purpose IN ('CONTRIBUTION','TOPUP','VOUCHER_FUND')),
    CONSTRAINT ck_pin_status  CHECK (Status IN ('PENDING','SUCCESS','FAILED','EXPIRED','CANCELLED')),
    CONSTRAINT ck_pin_method  CHECK (Method IN ('card','bank_transfer','ussd')),
    CONSTRAINT ck_pin_amounts CHECK (Amount > 0 AND FeeAmount >= 0 AND TotalAmount = Amount + FeeAmount),
    CONSTRAINT ck_pin_contribution CHECK (Purpose <> 'CONTRIBUTION' OR Amount = 5000.00),
    CONSTRAINT ck_pin_bc_paid CHECK (BoardContributionId IS NULL OR Status = 'SUCCESS')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC;

CREATE TABLE ledger_entry (
    Id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    Uuid           CHAR(36)        NOT NULL,
    OwnerType      VARCHAR(20)     NOT NULL,                  -- PERSONAL_IDENTITY | ADMIN_FLOAT
    OwnerId        BIGINT UNSIGNED NULL DEFAULT NULL,         -- personal_identity.Id (NULL for ADMIN_FLOAT)
    Direction      VARCHAR(6)      NOT NULL,                  -- DEBIT | CREDIT
    Amount         DECIMAL(15,2)   NOT NULL,                  -- always positive; Direction gives the sign
    FeeAmount      DECIMAL(15,2)   NOT NULL DEFAULT 0.00,
    NetAmount      DECIMAL(15,2)   NOT NULL,
    Currency       CHAR(3)         NOT NULL DEFAULT 'NGN',
    TxnType        VARCHAR(30)     NOT NULL,                  -- CONTRIBUTION_PAYIN | CONTRIBUTION_SETTLEMENT | FEE | ...
    ReferenceType  VARCHAR(30)     NOT NULL,                  -- PAYMENT_INTENT | ...
    ReferenceId    BIGINT UNSIGNED NOT NULL,
    Narration      VARCHAR(255)    NULL DEFAULT NULL,
    BalanceAfter   DECIMAL(15,2)   NOT NULL,                  -- owner's running ledger balance (CREDIT +, DEBIT −)
    CreatedAt      DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3),

    PRIMARY KEY (Id),
    UNIQUE KEY uq_le_uuid      (Uuid),
    UNIQUE KEY uq_le_reference (ReferenceType, ReferenceId, TxnType),
    KEY idx_le_owner           (OwnerType, OwnerId, Id),

    CONSTRAINT ck_le_owner     CHECK (OwnerType IN ('PERSONAL_IDENTITY','ADMIN_FLOAT')),
    CONSTRAINT ck_le_owner_id  CHECK ((OwnerType = 'PERSONAL_IDENTITY') = (OwnerId IS NOT NULL)),
    CONSTRAINT ck_le_direction CHECK (Direction IN ('DEBIT','CREDIT')),
    CONSTRAINT ck_le_amount    CHECK (Amount > 0 AND FeeAmount >= 0 AND NetAmount >= 0),
    CONSTRAINT ck_le_txn_type  CHECK (TxnType IN ('CONTRIBUTION_PAYIN','CONTRIBUTION_SETTLEMENT','FEE','PAYOUT',
                                                 'VOUCHER_ISSUE','VOUCHER_REDEEM','ADJUSTMENT'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC;

ALTER TABLE contribution_payment
    DROP CHECK ck_cp_method;
ALTER TABLE contribution_payment
    ADD CONSTRAINT ck_cp_method CHECK (PaymentMethod IN ('CASH','BANK_TRANSFER','CARD','USSD','REINSERTION_CREDIT')),
    ADD COLUMN PaymentIntentId BIGINT UNSIGNED NULL DEFAULT NULL AFTER PaymentReference,
    ADD UNIQUE KEY uq_cp_payment_intent (PaymentIntentId),
    ADD CONSTRAINT fk_cp_payment_intent FOREIGN KEY (PaymentIntentId) REFERENCES payment_intent (Id);

INSERT INTO system_setting (SettingKey, SettingValue, Description) VALUES
    ('CONTRIBUTION_PROCESSING_FEE_FIXED',   '0.00',  'Pay-in processing fee, fixed NGN (Payments PRD §5); shown in every quote'),
    ('CONTRIBUTION_PROCESSING_FEE_PERCENT', '0.00',  'Pay-in processing fee, % of the 5000 contribution (Payments PRD §5)'),
    ('CONTRIBUTION_FEE_ABSORBED',           'false', 'true = the cooperative absorbs the processing fee; the member pays 5000 only (Payments PRD §3.1)'),
    ('PAYMENT_INTENT_TTL_MINUTES',          '30',    'Minutes before a PENDING pay-in intent expires (Payments PRD §3.3)')
ON DUPLICATE KEY UPDATE SettingKey = SettingKey;
