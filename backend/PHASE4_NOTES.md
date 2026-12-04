# Phase 4 — Progression, Payouts, Reinsertion: notes

Scope: the progression engine, `payout_ledger` status flow, L9 reinsertion, wallet credits and two
admin payout endpoints. No UI. Phase 5 (RBAC hardening + OpenAPI freeze) is **not** started.

## 1. What was built

| Deliverable | Where |
|---|---|
| Progression engine (≙ `sp_AdvanceBoardLevel`, `fn_GetPayoutAmount`, `fn_GetMinPartnersForLevel`) | `src/Application/Board/ProgressionService.php` — calls the PRD procedures, keeps no amounts of its own |
| Reinsertion (≙ `sp_ProcessReinsertion`) | migration `0029_reinsertion_settles_l9_payout.sql` (same signature, see §3) |
| Mark paid (≙ `sp_RecordPayoutPaid`) | `src/Application/Payout/PayoutService.php` → `CALL sp_RecordPayoutPaid` |
| Background trigger | `BoardProgressionJob`, pushed after a referred BC is committed (REQ-BP-007) |
| Recovery | `bin/progression.php` (`composer progression:sweep`) — idempotent |
| Admin endpoints | `POST /api/v1/admin/payouts/batch-run`, `POST /api/v1/admin/payouts/{uuid}/mark-paid` |
| Admin login (not in PRDs, §5) | `POST /api/v1/admin/auth/login`, migration `0030_create_admin_session.sql`, `bin/admin-create.php` |
| Notifications | `board.graduated`, `payout.credited`, `reinsertion.completed` (inline-HTML templates) |
| Audit | `LEVEL_ADVANCED` (procedure), `REINSERTION_COMPLETED` (procedure), `PAYOUT_BATCH_RUN`, `PAYOUT_MARKED_PAID` (+ procedure's `PAYOUT_PAID`), `ADMIN_LOGIN_*`, `ADMIN_USER_CREATED` |
| Tests | `tests/Integration/Http/Phase4CriticalTest.php` (T1–T5) → `tests/REPORT.md`; `AdminPayoutApiTest.php` (11) |

## 2. When a BC advances — partner count

REQ-BP-002 says a BC advances "when the minimum partner count under it is satisfied", and
`fn_GetMinPartnersForLevel` gives L1 1, L2 4, L3 8, L4 16, L5 32, L6 64, L7 128, L8 256, L9 512.

**Rule used:** `partners = TotalPartnersUnder + 1` (the BC counts itself). Advance from L(n) to L(n+1) while
`partners >= fn_GetMinPartnersForLevel('L(n+1)')`.

Why: L1 needs "1 partner" and a new BC has nobody under it, so the BC itself must be the first partner.
It is also the only reading under which the PRD's 512-member acceptance scenario
(AI-Native PRD §11.1 / Proposal §5.2) works out. T4 reproduces it exactly:

| Final level | L1 | L2 | L3 | L4 | L5 | L6 | L7 | L8 | L9 |
|---|---|---|---|---|---|---|---|---|---|
| BCs | 384 | 64 | 32 | 16 | 8 | 4 | 2 | 1 | 1 |

Inflow 2,560,000 · gross payouts 1,890,000 · net 1,885,000 · surplus 670,000 — all asserted in T4.
(Counting only `TotalPartnersUnder` would leave the root at L8 with 511 partners and never reach L9.)

A BC can advance several levels in one evaluation. Each step is a separate `sp_AdvanceBoardLevel` call, so
every level gets its own ledger row, audit row and `board.graduated` email.

Every BC placed under a parent triggers the job. *(Updated 2026-12-04, Phase 3 Domain Rules: a BC without a referral code is now auto-assigned under the entry node, so it has ancestors too; see PHASE3_NOTES §8.5.)*

## 3. Q1 resolved — L9 double credit

Phase 1 flagged that the original `sp_ProcessReinsertion` credited 370000 directly while the L9 ledger row
stayed `CALCULATED`, so a Treasurer could mark it paid and credit it again.

The PRD's own `sp_RecordPayoutPaid` comment says it is "for non-L9 or after reinsertion already handled".
Migration **0029** therefore redefines `sp_ProcessReinsertion` (same signature, same effects) so that it
also **settles the L9 row**: `Status = PAID`, `PaymentReference = 'REINSERTION'`, and the wallet transaction
carries `RelatedPayoutId`. On top of that:

* batch-run never moves an L9 row to `READY`;
* mark-paid on any L9 row returns `422 BUSINESS_RULE_VIOLATION`;
* if the L9 row was already `PAID`, the procedure does not credit again.

T4 asserts exactly one wallet credit of `370000.00`.

## 4. Payout status flow and mark-paid replay rules

`CALCULATED` (advance) → `READY` (batch-run) → `PAID` (mark-paid). `FAILED` exists in the schema but no
PRD says who sets it; nothing in Phase 4 does.

| Payout state | mark-paid result |
|---|---|
| `READY` | 200, `sp_RecordPayoutPaid` credits the wallet once, `payout.credited` queued |
| `PAID`, same `PaymentReference` | 200 + `Idempotent-Replayed: true`, no credit (safe retry) |
| `PAID`, different reference | 409 |
| `CALCULATED`, `FAILED`, any L9 | 422 `BUSINESS_RULE_VIOLATION` |
| unknown Uuid | 404 |

`{id}` in `/admin/payouts/{id}/mark-paid` is the payout's **Uuid**, as for every other resource.
Concurrent mark-paid calls are safe: the procedure locks the row and signals if it is no longer `READY`;
the loser falls through to the replay rules.

## 5. Admin login — a necessary addition not in the PRDs

The Phase 4 prompt requires role-protected admin routes ("Super Admin minimum"), and the Admin Web PRD says
"Auth: JWT + Role claims, same backend". No PRD defines the endpoint, so a **minimal** one was added:

* `POST /api/v1/admin/auth/login` `{Email, Password}` → `{AccessToken, ExpiresIn: 900, AdminUser}`.
* Separate JWT audience (`JWT_ADMIN_AUDIENCE`, default `digital-adashe-admin`): member tokens fail on admin
  routes and admin tokens fail on member routes (tested both ways).
* Each token is tied to an `admin_session` row (migration 0030). The role and `IsActive` are read from
  `admin_user` on every request, so a role change, deactivation or revoked session applies immediately.
* Rate limited per IP and per Email; every attempt audited.
* No refresh token, logout, invite or password reset for staff yet — **Phase 5**.
* Accounts are created with `composer admin:create` (password from STDIN or `ADMIN_PASSWORD`, never argv,
  min 12 characters).

Role matrix (Detailed Endpoints PRD §7, REQ-PAY-003, Admin Web PRD §2.1):

| Route | SUPER_ADMIN | CEO | TREASURER | others |
|---|---|---|---|---|
| batch-run | ✔ | ✔ | ✔ | 403 |
| mark-paid | ✔ | 403 | ✔ | 403 |

## 6. Not implemented in Phase 4 (deliberately)

These PRD items are outside the Phase 4 deliverables, so they were not built:

* **REQ-BP-003 / REQ-BP-004** — board splits and "follow the leader" (board instances, `board_matrix`,
  `MatrixId`, `PositionInMatrix`). Progression uses the BC's own subtree count instead.
* **REQ-RI-005** — after reinsertion, the old BC's children becoming roots of their own boards.
* ~~Where the reinserted new BC is placed: a new root.~~ **Done 2026-12-04 (§10):** it is placed by PlacementService.
* Weekly scheduling of batch-run (`WeeklyPayoutBatchJob`): the endpoint is manual; a cron can call it.
* Withdrawal of wallet funds, surplus → risk fund (`sp_AllocateSurplusToRiskFund`).

## 7. Open questions (carried forward)

| # | Question |
|---|---|
| Q2 | `referral_event.BonusPaid` is never set by any PRD procedure. Should it be set when the L2 bonus row is created or when it is paid? |
| Q13 | Organic BCs and reinserted BCs become new roots. Should they be placed somewhere (e.g. under a company root)? |
| Q15 | Payments are self-declared and confirmed immediately. Admin Web PRD lists TREASURER "contribution confirmation" — that would be a later phase. |
| Q16 (new) | Who sets a payout to `FAILED`, and how is it retried? |
| Q17 (new) | Is a "weekly cycle" filter needed in batch-run (e.g. only rows created before the cut-off)? The PRD says "all CALCULATED payouts". |

## 8. Upgrading an existing dev database

```bash
php bin/db.php migrate          # applies 0029 and 0030 (needs the migration account, as in Phase 1)
composer progression:sweep      # BCs from Phase 3 testing that are already eligible will advance now
composer admin:create -- --email=you@example.org --name="Your Name" --role=SUPER_ADMIN
```

Performance (NFR-PERF-002, < 60 s for a 512 network). T4 creates the 512 BCs over the API with the
production (deferred) queue, then times the engine doing exactly what the 511 `BoardProgressionJob`s do.
Sending the emails is a separate job and is not part of the timing.

The engine reads each ancestor chain in one query, reads the level table once, and writes each job's
notifications in one transaction. For the 512 network that is about 2,900 SQL statements and **384 commits**
(256 `sp_AdvanceBoardLevel` + 1 `sp_ProcessReinsertion`, which each commit by design, + 1 notification batch per
job that advanced something). Sandbox: 1.2 s at 0.6 ms per commit.

On a slow dev MySQL the commits dominate: 384 × 150 ms ≈ 58 s. T4's failure message prints the measured
commit latency, and `tests/REPORT.md` records it. Laragon's MySQL 8 has the binary log on and flushes to disk
on every commit, which on Windows is often 50–200 ms. For a **development machine only** you can add to
Laragon's `my.ini` under `[mysqld]` and restart MySQL:

```ini
skip-log-bin                        # no binary log on the dev box (also removes the SUPER need for routines)
innodb_flush_log_at_trx_commit = 2  # flush the redo log once per second instead of on every commit
```

Do **not** use these settings in production: they trade crash durability for speed.

## 9. Failure handling

* The `BoardProgressionJob` is queued only after the BC is committed and the placement lock is released.
  If the job fails, the queue runner logs it (`[adashe] job=BoardProgressionJob …`) and the BC create still
  returns 201; `composer progression:sweep` re-evaluates anything left behind.
* The test suite takes a MySQL lock on the test database for the whole run. A second run against the same
  `_test` database (e.g. `composer evidence:phase4` while `composer test` is still running) stops at once
  with "Another test run is already using …" instead of rebuilding the database under the first run.
* When an API call in a test returns 500, the assertion message now includes the server-side exception.

## 10. Domain Rules addendum v1.0 — commissions and reinsertion placement (2026-12-04)

Prompt: `AI_PROMPTS/PHASE_04_Commissions_Reinsertion.md`; source: Domain Rules §6, §6.1, §7, §8.1. No amount changed.

### 10.1 What was added

| Deliverable | Where |
|---|---|
| `CommissionService.onLevelAdvance(bcId, level) → CommissionPosting[]` | `src/Application/Board/CommissionService.php`, `src/Domain/Board/CommissionPosting.php` |
| `CommissionFallbackPolicy` (`system_setting COMMISSION_FALLBACK_POLICY`, seeded `UPLINE`) | migration `0036`; validated on `PATCH /admin/settings/{key}` (UPLINE / SURPLUS) |
| Commission ledger | new table `commission_posting` (one row per commission, `uq_cpost_source_level`) + `payout_ledger.SourceBcId` / generated `TxnType` (`LEVEL_PAYOUT`, `REFERRAL_BONUS`, `REFERRAL_BONUS_FALLBACK`) |
| Eligibility | SQL function `fn_ReferralCommissionIneligibility(bc)` — NULL = eligible |
| `ReinsertionService.process(bcId)` | `src/Application/Board/ReinsertionService.php`: `sp_ProcessReinsertion`, then `PlacementService.place` (placement_log Mode `REINSERTION`) |
| Recovery | `composer progression:sweep` also resolves `PENDING_FALLBACK` postings and places reinsertion BCs left unplaced |
| Tests | `Phase4CriticalTest` T4 (reinsertion placement), T6, T7, T8 → `tests/REPORT.md` |

### 10.2 The commission rule as implemented

The only referral commission in the PRDs is the L2 bonus (`fn_GetPayoutAmount('L2')` = 1250.00), earned by the
**advancing BC** when it has `HasReferred = 1` (somebody joined with its code). That BC is the "direct referrer".

| Advancing BC at L2 | Result |
|---|---|
| `HasReferred = 0` (incl. a spillover-only parent) | nothing — 0, no fallback (T2, T6) |
| `HasReferred = 1`, eligible | `REFERRAL_BONUS` payout row for the BC + posting `DIRECT` (T3) |
| `HasReferred = 1`, **not eligible** | no payout for the BC; posting `PENDING_FALLBACK` written in the same transaction as the advance; `CommissionService` then applies the policy (T7, T8) |

* **Eligible** = BC `ACTIVE`, `HasReferred = 1`, member `AccountStatus = ACTIVE` (a SUSPENDED or CLOSED member is not paid),
  and **not already paid**: the BC has not received an L2 referral bonus this cycle (`ReferralBonusPaid = 0`).
  *(Migration 0037, 2026-12-05, from the user's Phase 4 spec item 4 "suspended, blocked, policy, already paid".)*
  So a BC receives **at most one 1250.00 L2 bonus per cycle**, its own or a fallback, and `uq_pl_bc_level`
  (one payout per BC per level) enforces it again in the database. A BC that received a fallback has used its
  bonus: when it reaches L2 itself, its own bonus goes to the fallback policy. A reinserted BC is a new cycle.
* **UPLINE** (default; Domain Rules §6 order "(1) upline, or (2) surplus"): walk the *referral* line —
  `ReferredByBcId`, then that BC's `ReferredByBcId`, … ("commissions use ReferredBy", §6) — and pay the first BC that
  is eligible and belongs to a **different member**: `payout_ledger` row on that BC, `TxnType REFERRAL_BONUS_FALLBACK`,
  `SourceBcId` = the BC that earned it, `CALCULATED`, then the normal batch-run / mark-paid path. None → surplus.
* **SURPLUS**: `risk_fund_ledger` INFLOW `SURPLUS_ALLOCATION` 1250.00 (running balance as `sp_AllocateSurplusToRiskFund`).
* **Once only**: the posting row is locked and moved to `POSTED` together with its payout / risk-fund row;
  `uq_cpost_source_level`, `uq_cpost_payout`, `uq_cpost_risk_fund` and `uq_pl_bc_level` refuse a duplicate in the
  database (T7 asserts both). (0036 briefly used `uq_pl_bc_level_source`; 0037 restored `uq_pl_bc_level`.)
* Audit: `LEVEL_ADVANCED` now carries `Commission` (`DIRECT` / `PENDING_FALLBACK`) and `IneligibleReason`;
  `COMMISSION_FALLBACK` for each fallback, `RISK_FUND_ALLOCATED` for a surplus row.

### 10.3 Reinsertion placement (§7)

`sp_ProcessReinsertion` is unchanged (gross 375000 − fee 5000 = net 370000 once, old BC `REINSERTED`, new BC L1 /
Bronze-3, `CycleNumber + 1`, `HasReferred` preserved). Then, under the placement lock, the new BC gets a CSPRNG
referral code (the procedure's UUID-based code is never shown) and is placed by `PlacementService` from the same
entry node as an auto-assignment (`PLACEMENT_ENTRY_BC_UUID`, else ACTIVE roots oldest first; BFS, max 2 directs,
same-person rule). It is not a referral (`ReferredByBcId` NULL). Its new uplines are then re-evaluated, like after any
placement. The `reinsertion.completed` email is sent after placement.

"Prefer same line / matrix policy" (§7): matrices (`MatrixId`) are not modelled yet, so "the matrix policy" is the
configured entry node. A reinsertion BC created before this change that already has its own children stays a root.

### 10.4 Decisions to confirm (D-C1 … D-C4)

| # | Decision taken | Alternative |
|---|---|---|
| D-C1 | "Ineligible" = member account not ACTIVE (or BC not ACTIVE), or BC already paid an L2 bonus this cycle. The schema has no separate "blocked" or "policy" flag; SUSPENDED / CLOSED cover blocking | add KYC status or other policy flags |
| D-C2 | Fallback walks the **referral** line (`ReferredByBcId`) | walk the placement tree (`PlacementParentBcId`) |
| D-C3 | **Changed 2026-12-05:** an upline that already had its L2 bonus this cycle is skipped ("already paid"). In practice most fallbacks therefore reach the surplus / risk fund, because a referrer usually reaches L2 before the BCs it referred | let such an upline receive a second 1250.00 |
| D-C4 | Unknown policy value → SURPLUS (no person is paid by a misconfiguration) | refuse to resolve until fixed |
