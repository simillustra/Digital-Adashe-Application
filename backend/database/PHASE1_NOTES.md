# Phase 1 — Design notes, PRD deviations, open questions

Source of truth: `Digital_Adashe_Full_PRD_Database_Schema.docx` v1.0.
Every column, type, nullability and default comes from PRD §2. Every view, function
and procedure body comes from PRD §3–§5. Index names come from PRD §6, and seed
values from PRD §7.

**No business amount or rule has been changed.** Everything below is additive
hardening, null-safety, or bookkeeping. Each item is tagged in the SQL
(`[GUARD]`, `[AUDIT]`, `Deviation`).

## 1. Additive deviations from the PRD

| # | Where | What | Why |
|---|-------|------|-----|
| D1 | All tables | Enum-like columns get `CHECK` constraints using the exact value lists in the PRD | PRD §1 allows "CHECK or application-level validation". The DB rejects invalid states even if app code has a bug. |
| D2 | All tables with `UpdatedAt` | `ON UPDATE CURRENT_TIMESTAMP(3)` | PRD gives default CURRENT only. This keeps `UpdatedAt` honest for ad-hoc admin updates. Procedures still set it explicitly. |
| D3 | `board_contribution`, `contribution_payment` | `CHECK (ContributionAmount = 5000.00)`, `CHECK (Amount = 5000.00)` | PRD: "Always 5000". |
| D4 | `payout_ledger` | `CHECK (NetAmount = GrossAmount − ReinsertionFee)` and `CHECK (ReinsertionFee = 0 OR Level = 'L9')` | PRD: "Gross − Fee", "5000 only at L9". |
| D5 | `reinsertion_log` | `UNIQUE (OldBcId)`, `UNIQUE (NewBcId)`, `CHECK (NetPayout = GrossPayout − FeeAmount)` | One reinsertion per completed BC (replay protection). |
| D6 | `wallet_transaction` | Sign check: `PAYOUT_CREDIT` > 0, `WITHDRAWAL`/`BENEFIT_DEBIT` < 0, `ADJUSTMENT` ≠ 0 | PRD: "Signed: + credit, − debit". |
| D7 | All FK columns, a few status columns | Extra indexes beyond PRD §6 (named `idx_*`) | FK lookups and admin filters. All 16 PRD §6 indexes exist with the PRD names. |
| D8 | `audit_log` | Append-only triggers (`trg_audit_log_no_update` / `_no_delete`), in migration 0021 | PRD: "Append-only log". Needs SUPER to create (see README). |
| D9 | Functions | `NO SQL` added to the PRD characteristics. `fn_GenerateUuid` gets `NO SQL`. | Avoids error 1418 under binary logging. Bodies are unchanged. |
| D10 | Procedures | `[GUARD]` validation: BC exists / is ACTIVE, advance exactly one level, reinsertion only from L9 + ACTIVE, placement target exists / not already placed / not self, allocation amount > 0 | Rejects invalid or replayed calls. No amounts change. |
| D11 | Procedures | `[AUDIT]` rows added to `sp_RecordPayoutPaid` (`PAYOUT_PAID`), `sp_PlaceInMatrix` (`BC_PLACED`), `sp_AllocateSurplusToRiskFund` (`RISK_FUND_ALLOCATED`). Amount detail added to existing audit `NewValues`. | Global rule: every state change → `audit_log`. |
| D12 | `sp_CreateBoardContribution` | Sets `ContributionReceivedAt = NOW(3)` together with `ContributionStatus = 'RECEIVED'`, and locks the identity row | Consistency and concurrency safety. |
| D13 | `sp_ProcessReinsertion` | Uses `fn_GetPayoutAmount('L9')` − 5000.00 instead of the literals 375000 / 370000 | Same numbers, single source of truth. Tests assert 375000 / 5000 / 370000. |
| D14 | `v_risk_fund_balance`, `v_admin_dashboard_kpis` | Outer `COALESCE(…, 0)` on the latest-balance subquery. `VerifiedIdentities` excludes soft-deleted rows. | The PRD SQL returns NULL on an empty ledger. Soft-delete consistency with `TotalIdentities`. |
| D15 | Seed | Filled in the empty `Description` text for `PAYOUT_L3..L9` | Keys and values are verbatim. |
| D16 | Runner | `schema_migration` bookkeeping table (Id, Migration, Checksum, AppliedAt) | Migration tracking. Not a business table. |

`sp_AdvanceBoardLevel` does **not** check `fn_GetMinPartnersForLevel`, matching the PRD
body. The Phase 4 engine must check partners before calling it. The Phase 5
force-advance bypasses the check, with a mandatory reason.

## 2. Procedure status

| Procedure | Status |
|-----------|--------|
| `sp_CreatePersonalIdentity` | Full |
| `sp_CreateBoardContribution` | Full. Placement is separate, per PRD. |
| `sp_AdvanceBoardLevel` | Full. Partner-count check belongs to the app (Phase 4). |
| `sp_ProcessReinsertion` | Full |
| `sp_RecordPayoutPaid` | Full |
| `sp_PlaceInMatrix` | **Documented stub**, per the PRD's "Simplified" note. Fills left then right under the given upline, and signals when the upline is full. Spill-over search, `MatrixId`, `PositionInMatrix` and `TotalPartnersUnder` maintenance belong to Phase 3. |
| `sp_AllocateSurplusToRiskFund` | Full |

`fn_CountDownlines` counts **direct** downlines only, as the PRD placeholder does.

## 3. Open questions — need a decision before the phase named

| # | Phase | Question |
|---|-------|----------|
| Q1 | **4 (hard gate)** | **Possible L9 double credit.** Advancing to L9 writes a `payout_ledger` row (gross 375000 / fee 5000 / net 370000, `CALCULATED`). `sp_ProcessReinsertion` then credits the wallet 370000 directly but never touches that ledger row. If the batch run later moves the L9 row to `READY` and someone runs mark-paid, the member is credited 370000 **again**. Options: (a) reinsertion marks the L9 ledger row `PAID` and links it via `wallet_transaction.RelatedPayoutId`; (b) mark-paid refuses L9 rows. (a) keeps the ledger complete. The PRD needs to choose. |
| Q2 | 4 | `referral_event.BonusPaid`, `PaidAt` and `PayoutLedgerId` are never set by the PRD procedures. `board_contribution.ReferralBonusPaid` is set to 1 when the L2 row is *calculated*, not when it is paid. Confirm the intended lifecycle. |
| Q3 | 5 | `fn_GetPayoutAmount` hard-codes amounts (PRD: "single source of truth"), but `system_setting` holds the same values. If admins can edit settings in Phase 5, the two will diverge. `verify` cross-checks them today. Decide: settings read-only for payout keys, or the function reads settings. |
| Q4 | 5 | `security_incident.ReportedBy` is marked FK with no target table. Linked to `admin_user` here. Confirm it should not also allow members. |
| Q5 | 2 | `NOW(3)` uses the session time zone. Recommend the API sets `time_zone = '+00:00'` on every connection (UTC storage). |

## 4. Process note

`PROGRESS.md` shows Phase 0 as `NOT STARTED`, although the Phase 0 skeleton exists.
Phase 1 was built on request. A reviewer should confirm Phase 0's gate,
including `composer install` on the dev machine.
