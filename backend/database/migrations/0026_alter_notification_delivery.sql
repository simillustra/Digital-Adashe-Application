-- =============================================================================
-- 0026 · notification delivery tracking                      (Phase 2, additive)
-- Backend API-First PRD §2.10 / §8: every send attempt is recorded with
-- Status (QUEUED -> SENT | FAILED), ProviderMessageId and error text. The
-- Schema PRD's notification table has no such columns, so they are added here.
-- Channel keeps the Schema PRD values (IN_APP/SMS/EMAIL/PUSH); adapters use
-- lower-case keys (email/sms/whatsapp/push) and are mapped in code.
-- Body stores a plain-text summary only — never the rendered email, so reset
-- tokens are not kept at rest.
-- =============================================================================

ALTER TABLE notification
    ADD COLUMN TemplateKey        VARCHAR(80)   NULL DEFAULT NULL   AFTER Channel,
    ADD COLUMN Recipient          VARCHAR(150)  NULL DEFAULT NULL   AFTER TemplateKey,
    ADD COLUMN Status             VARCHAR(20)   NOT NULL DEFAULT 'QUEUED' AFTER IsRead,
    ADD COLUMN Attempts           INT UNSIGNED  NOT NULL DEFAULT 0  AFTER Status,
    ADD COLUMN ProviderMessageId  VARCHAR(150)  NULL DEFAULT NULL   AFTER Attempts,
    ADD COLUMN ErrorMessage       VARCHAR(255)  NULL DEFAULT NULL   AFTER ProviderMessageId,
    ADD COLUMN UpdatedAt          DATETIME(3)   NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
    ADD KEY idx_nt_status (Status, CreatedAt),
    ADD CONSTRAINT ck_nt_status CHECK (Status IN ('QUEUED','SENT','FAILED'));
