-- =============================================================================
-- 0033 · money uniqueness guards                                (Phase 9, additive)
-- Defence in depth for "no double payout / no double credit" (Phase 9 index review,
-- backend/PHASE9_NOTES.md §4). The procedures already prevent both with row locks;
-- these keys make the DATABASE refuse a duplicate even if a future code path or a
-- manual fix tries to write one.
--
--  · payout_ledger: one payout per Board Contribution per level (the L2 referral bonus
--    IS the L2 payout; a reinsertion creates a NEW BC, so cycles never collide).
--  · wallet_transaction: a payout is credited to a wallet at most once
--    (mark-paid or reinsertion). NULLs (non-payout rows) are not constrained.
--
-- Pre-check (run before deploying to a database with existing data; must return no rows):
--   SELECT BoardContributionId, Level, COUNT(*) FROM payout_ledger GROUP BY 1, 2 HAVING COUNT(*) > 1;
--   SELECT RelatedPayoutId, COUNT(*) FROM wallet_transaction WHERE RelatedPayoutId IS NOT NULL GROUP BY 1 HAVING COUNT(*) > 1;
-- =============================================================================

ALTER TABLE payout_ledger
    ADD UNIQUE KEY uq_pl_bc_level (BoardContributionId, Level);

-- The unique key also serves the RelatedPayoutId foreign key, so the plain index goes.
ALTER TABLE wallet_transaction
    ADD UNIQUE KEY uq_wt_payout (RelatedPayoutId),
    DROP KEY idx_wt_payout;
