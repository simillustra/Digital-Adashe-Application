-- =============================================================================
-- 0028 · contribution_payment reference lookup                (Phase 3, additive)
-- Supports the check that one bank-transfer reference cannot fund two Board
-- Contributions (see backend/PHASE3_NOTES.md D3). Not UNIQUE: CASH references
-- are optional/free text, and FAILED rows may repeat a reference.
-- =============================================================================

ALTER TABLE contribution_payment
    ADD KEY idx_cp_method_reference (PaymentMethod, PaymentReference);
