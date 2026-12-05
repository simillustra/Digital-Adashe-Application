# Phase 3 — Board Contribution + Placement: algorithm, decisions, open questions

> **Updated 2026-12-04 for the Domain Rules addendum v1.0** (`docs/Digital_Adashe_Domain_Rules_Boards_Referral_Placement.docx`,
> prompt `AI_PROMPTS/PHASE_03_Domain_Placement_Referral.md`). What changed is in **§8**; §2–§6 are corrected where
> the addendum overrides them (auto-assign, 400 for an invalid code, payment gate, new audit actions).

Sources:
- Domain Rules addendum v1.0 §2–§6, §8–§10 (boards, referral, placement)
- Detailed Endpoints PRD v1.1 §1.1 (Idempotency-Key), §3 (`/me/board-contributions`), §4 (board-contributions)
- Backend API-First PRD §2.6 (`bc.created`), §3 and REQ-API-BC-01/02
- Database Schema PRD §2, §3.2 and §5.2 / §5.6
- AI-Native PRD REQ-BC-001…005; Investment Proposal §4.2–4.3 (optional referrals, multiple BCs per person)

No amount changed: `ContributionAmount` is always 5000.00 and the referral event records `BonusAmount` = `fn_GetPayoutAmount('L2')` = 1250.00. **No bonus is paid in Phase 3:** the L2 bonus belongs to progression (Phase 4).

## 1. Endpoints

| Method | Path | Notes |
|---|---|---|
| POST | `/api/v1/board-contributions` | Bearer + **Idempotency-Key (UUID) required**. KYC must be VERIFIED (else 403). |
| GET | `/api/v1/board-contributions/{uuid}` | Own BCs only; another member's BC → 404 (no existence leak). |
| GET | `/api/v1/board-contributions/{uuid}/status` | `ContributionStatus` + `ReinsertionStatus` (REQ-API-BC-02), from `v_board_contribution_status`. |
| GET | `/api/v1/me/board-contributions` | `status` filter, `page`, `per_page` (≤100). Meta `{page, per_page, total, total_pages}`. Newest first. |

All four routes are authenticated and rate-limited to 120/min per member.

## 2. What POST does: one database transaction

1. **Idempotency.** Reserve `(member, key)` in `idempotency_key`. A concurrent duplicate blocks on the unique index, then replays the result.
2. **KYC.** Lock the member's `personal_identity` row and require `KycStatus = VERIFIED` (REQ-API-BC-01).
3. **Sponsor** (`ReferralService::resolveSponsor`). A code must exist and its BC must be ACTIVE (else **400** `VALIDATION_ERROR`), and must not be the member's own (422). No code → automatic assignment (§8).
4. **Payment gate** (`ContributionGate::assertPaid`). Nothing is written unless the payment is SUCCESS. Today's gate (`DeclaredPaymentGate`) also refuses a `BANK_TRANSFER` reference already used by a non-FAILED payment → 409 (D3).
5. **Insert the BC:** L1 / Bronze-3, 5000.00, `ContributionStatus = RECEIVED`, `Status = ACTIVE`, with a new unique 10-character `ReferralCode`.
6. **Payment.** Insert a `contribution_payment` row (5000.00, CONFIRMED).
7. **Referral side effects.** Referrer `HasReferred = 1`, plus a `referral_event` row (1250.00, `BonusPaid = 0`).
8. **Totals.** `personal_identity.TotalContributed += 5000.00`.
9. **Audit** `BC_CREATED` (MEMBER actor, IP, User-Agent).
10. **Placement** (`PlacementService::place`, §3). Fill the slot, add +1 to `TotalPartnersUnder` on every ancestor, set `PlacementSponsorBcId`, write `placement_log`, then **audit** `REFERRAL_ASSIGNED`, `PLACEMENT` and (if the parent is not the sponsor) `SPILLOVER`.
11. **Store the response** for replay, then queue the **`bc.created`** email (if the member has an email).

Steps 5–9 have exactly the effects of the PRD procedure `sp_CreateBoardContribution`. A test (`testApiCreateMatchesSpCreateBoardContribution`) compares the rows both paths write.

The API does not *call* the procedures. `sp_CreateBoardContribution` and `sp_PlaceInMatrix` each `COMMIT` internally, so chaining them could leave a BC created but unplaced. Running it all in one PHP transaction keeps create + place atomic: the "or equivalent" the deliverable allows. The procedures remain available for operations use.

Any error (403, 409, 422, crash) rolls back everything, including the idempotency reservation. The member can fix the problem and retry **with the same key** (tested).

## 3. Placement algorithm (REQ-BC-003, REQ-BC-004)

Code: `src/Domain/Board/PlacementPolicy.php` (pure, unit-tested); persistence in `BoardContributionRepository`.

```
input: referrer BC R, new BC's Personal Identity P

level ← [R]; depth ← 1
while level not empty:
    load all children of the nodes in level            -- one query per level
    for node N in level (left → right):
        if N belongs to P: skip N                      -- (a) never directly UNDER the same person
        for side in [LEFT, RIGHT]:
            if N.side is empty
               and the other child of N does not belong to P   -- (b) never BESIDE the same person
            then return (N, side, depth)
    level ← children of level, in order (left child, right child per node)
    depth ← depth + 1
return none  → 422 BUSINESS_RULE_VIOLATION "No eligible placement slot"
```

- **"Fewer than 2 direct downlines → under the referrer"** is the first iteration (level = [R]).
- **"Otherwise spill to the leftmost open slot, breadth-first"** comes from the following levels, scanned left to right with LEFT before RIGHT. The search never leaves the referrer's subtree.
- **REQ-BC-004** ("a different person's contribution must intervene") is read as rules (a) + (b): see Q14.
  - Example: R has one child (person X). X joins again with R's code. Under X would be (a) and beside X would be (b), so there is no slot → 422, until someone else fills R's other slot.
- **No referral code:** automatic assignment (Domain Rules §4.2, see §8). The same search runs from the entry node instead of a referrer. Only the very first BC (or a BC that fits in no tree because of the same-person rule) becomes a root. *(Until 2026-12-04 every code-less BC became a root; that was Q13.)*
- **Writing the slot:** `UPDATE … SET LeftChildBcId = ? WHERE Id = ? AND LeftChildBcId IS NULL`, so the slot is only taken if it is still empty. Then `UplineBcId` is set on the new BC.
- **TotalPartnersUnder:** +1 on every ancestor, found with a recursive CTE. It counts **all** descendants in the tree (Q16).
- **Concurrency:** placements are serialised with a MySQL named lock (`GET_LOCK('adashe.bc_placement')`), taken **before** any row lock so lock ordering cannot deadlock.
  - Every create takes it now, because every create places.
  - If the lock is busy for 10 s → 503: retry with the same key.
- **Cost:** one query per tree level. A complete tree of 1,023 BCs needs 11 queries (unit-tested).
- **Not done in Phase 3:** `MatrixId`, `PositionInMatrix` and `board_matrix` rows. Board instances (Bronze 2×2 … Platinum 16×16), board completion and splitting are progression, i.e. Phase 4 (REQ-BP-003). This corrects the Phase 1 note, which said Phase 3.

## 4. Idempotency (Detailed Endpoints PRD §1.1, §4)

- **Required** on POST, and must be a UUID. Missing or invalid → 422 `VALIDATION_ERROR` (`details.Idempotency-Key`).
- **Scoped per member.** Two members may use the same UUID.
- **Same key + same normalised request** → the **stored original response, byte-identical**, with `201` and the header `Idempotent-Replayed: true`. Nothing is written: no second BC, payment, total, audit row or email.
- **Same key + different request** → `409 CONFLICT` ("Idempotency-Key already used", per the PRD).
- **Concurrent duplicate:** blocks until the first transaction finishes, then replays its result.
- The request hash covers method, path, `PaymentMethod`, `PaymentReference` and the upper-cased `ReferralCode`.
- The body is stored as `MEDIUMTEXT` (the MySQL `JSON` type would re-order keys).
- Keys never expire, so a reused key can never create a second BC.

## 5. Decisions (security / integrity; no business amounts)

| # | Decision | Why |
|---|---|---|
| D1 | Create + place run in PHP in one transaction instead of chaining the two PRD procedures | Atomicity (see §2); deliverable 5 allows "or equivalent"; a parity test checks the rows match |
| D2 | `PaymentMethod` accepts only `CASH` / `BANK_TRANSFER` | Detailed PRD §4. `REINSERTION_CREDIT` is created only by the system (`sp_ProcessReinsertion`) |
| D3 | A `BANK_TRANSFER` reference already used by a non-FAILED payment → 409 | One bank transfer must not fund two contributions. Not UNIQUE in the DB: CASH references are free text |
| D4 | Self-referral → 422 `BUSINESS_RULE_VIOLATION` | The bonus is for a member "who refers at least one **person**" (Proposal §4.2). Using your own code would earn your own BC the ₦1,250 at L2 |
| D5 | Referrer BC must be `ACTIVE` → else 422 | A REINSERTED/CYCLED_OUT BC has left the tree; at L9 its children become independent roots (REQ-RI-005) |
| D6 | Unknown, malformed or non-ACTIVE referral code → **400** `VALIDATION_ERROR` (not 404, not a silent re-assignment) | Domain Rules §4.1 + the updated Phase 3 prompt ("Invalid code → 400"); API-First PRD §3.1 maps 400 to `VALIDATION_ERROR`. *Was 422 before 2026-12-04* |
| D7 | Another member's BC → 404, not 403 | Prevents probing which BC ids exist |
| D8 | Referral codes: CSPRNG, 10 characters from `A–Z 2–9` without 0/O/1/I/L | PRD examples are 10 characters. Codes are read aloud and typed; the PRD procedure's `UUID()`-based codes are time-ordered and guessable |
| D9 | Body fields `ContributionAmount`, `CurrentLevel`, `HasReferred`… are ignored | Mass-assignment safety (tested) |
| D10 | `bc.created` email sent on create | API-First PRD §2.6: "Board Contribution activated" |

New migrations (additive): **0027** `idempotency_key`; **0028** index `contribution_payment(PaymentMethod, PaymentReference)`.

## 6. Open questions (decide before the phase named)

| # | Phase | Question |
|---|---|---|
| **Q15** | **3B** | **CLOSED 2026-12-04 by Phase 3B** (`PaymentIntentGate`, see `PHASE3B_NOTES.md`). ~~**Payment is self-declared** *(narrowed 2026-12-04: the create flow now goes through a `ContributionGate`; only the production gate, `DeclaredPaymentGate`, still trusts the declaration until the Pay-In phase 3B plugs in the payment service)*. The PRDs say "payment must be confirmed", but no PRD defines who confirms it. The API follows `sp_CreateBoardContribution`, which marks the payment `CONFIRMED` and the BC `ACTIVE` at once, based only on the member's own `PaymentMethod` / `PaymentReference`. AI-Native REQ-BC-001 mentions "manual confirmation or bank-transfer webhook". Should BCs start as `PENDING_PAYMENT` until a Treasurer confirms them (an admin endpoint in Phase 5), or does a webhook verify the transfer? **This is the biggest financial risk in the current design.**~~ |
| ~~Q13~~ | resolved | **Resolved by Domain Rules §4.2 (2026-12-04): auto-assign breadth-first from the entry node.** Original question: **Where do BCs without a referral code go?** Today: a new root (as the PRD procedure does). Then they only grow if their owner refers people, so organic members may never progress. Alternatives: a cooperative-owned root with global breadth-first spill, or spill under the oldest open tree. Business decision needed. |
| Q14 | now | **REQ-BC-004 interpretation.** "Successive positions" is implemented as *never directly under and never beside (same parent) a BC of the same person*. Should it also cover level-order neighbours across different parents (e.g. the right child of one node and the left child of the next)? |
| Q16 | 4 | `TotalPartnersUnder` counts **all** descendants in the binary tree. Phase 4 must confirm this is the count `fn_GetMinPartnersForLevel` (4, 8, 16 … 512) is compared with, or whether partners are counted per board instance. |
| Q17 | 4 | `HasReferred` is set on the **specific BC whose code was used**, per the PRD procedure; eligibility "persists for the rest of that BC cycle" (REQ-BP-005). Confirm that a member's other BCs don't inherit it. |
| Q1 | **4** | (From Phase 1) Possible L9 double credit. Still open; decide before Phase 4. |

## 7. Test coverage (Phase 3)

- `tests/Unit/Domain/PlacementPolicyTest.php` — 10 tests: BFS order for 14 placements, subtree confinement, the same-person rules, the no-slot case, one query per level, referral code format and uniqueness.
- `tests/Integration/Http/BoardContributionApiTest.php` — 20 tests:
  - KYC 403 (PENDING / REJECTED) and that a rejected attempt doesn't burn the key
  - create shape + all persisted side effects + `bc.created` email; the amount can't be overridden
  - validation; Idempotency-Key required; byte-identical replay that creates nothing; key reuse → 409; keys scoped per member
  - bank-reference reuse → 409
  - referral side effects + placement + BFS spill over 6 referrals + same-person rule
  - referral code rules (unknown / self / inactive)
  - reads: 404 for others; status after L9 + reinsertion with the Phase 1 procedures; list pagination / filter / ownership
  - parity with `sp_CreateBoardContribution`
- `AuthApiTest::testOpenApiFragmentsDocumentExactlyTheRegisteredRoutes` — every route is documented in an OpenAPI fragment and vice versa (11 routes).


## 8. Domain Rules addendum v1.0 (2026-12-04)

The updated Phase 3 prompt and the addendum add four things. All are backend-only; clients never compute placement.

### 8.1 Code map

| Domain Rules §8.1 | Code |
|---|---|
| `ReferralService.resolveSponsor(optionalCode) → SponsorDecision` | `src/Application/Board/ReferralService.php`, `src/Domain/Board/SponsorDecision.php` |
| `PlacementService.place(newBcId, sponsorDecision) → PlacementResult` | `src/Application/Board/PlacementService.php`, `src/Domain/Board/PlacementResult.php`; search order in `src/Domain/Board/PlacementPolicy.php` |
| `ContributionGate.assertPaid(identityId)` before place | `src/Application/Board/ContributionGate.php`; production `DeclaredPaymentGate.php`; test helper `tests/Support/MarkPaidContributionGate.php` (`markPaid()`) |
| Join flow | `POST /api/v1/board-contributions` (optional `ReferralCode` → pay gate → create + place, one transaction) |

### 8.2 Data fields (§9) — migration `0034_placement_sponsor_and_log.sql` (additive)

| Field | Meaning |
|---|---|
| `ReferralCode` | unchanged (unique, `uq_bc_referral`) |
| `ReferredByBcId` | marketing referral. Set **only** when the member typed that BC's code. Commission / `HasReferred` use it |
| `PlacementParentBcId` | tree parent after spillover. A `VIRTUAL` generated column equal to the PRD's `UplineBcId`, so the two names can never disagree |
| `PlacementSponsorBcId` | where the search started: the referrer, or the auto-assign entry node |
| `HasReferred` | flips to 1 only on the BC whose code was used. Spillover parents and auto-assign sponsors never get it |
| `placement_log` | one row per placed BC (`Mode` REFERRAL / AUTO_ASSIGN / ROOT, sponsor, parent, side, depth, `IsSpillover`). `uq_plog_bc` = a BC can be placed once |
| `system_setting.PLACEMENT_ENTRY_BC_UUID` | the "configured entry node" (§4.2). `AUTO` (seeded) = oldest ACTIVE root BC |

### 8.3 Auto-assign (no referral code, §4.2)

Entry candidates, in order: the BC named by `PLACEMENT_ENTRY_BC_UUID` (if it is ACTIVE), then every ACTIVE root BC,
oldest first (`CreatedAt`, then `Id`). The first candidate whose tree has an eligible slot under `PlacementPolicy`
(BFS, LEFT before RIGHT, max 2 directs, same-person rule) is the sponsor. None → the BC becomes a root (the first BC
ever). It is deterministic and audited (`REFERRAL_ASSIGNED` with `Mode = AUTO_ASSIGN`, `PLACEMENT`, `SPILLOVER`,
`placement_log`). It is **not** a referral: no `ReferredByBcId`, no `HasReferred`, no `referral_event`
(§4.2 "ReferredByBcId only if policy treats auto-assign as referral": no policy says so, so it doesn't).

### 8.4 Invariants (§6.1) and where they are enforced

| Invariant | Enforcement | Test |
|---|---|---|
| ≤ 2 direct children | only `LeftChildBcId` / `RightChildBcId` exist; slot claimed with `UPDATE … WHERE slot IS NULL`; `directChildCount` re-check | `testNoNodeEverHasMoreThanTwoChildrenAndTreeStaysConsistent`, spillover tests |
| no duplicate placement | `isPlaced` check + `placement_log.uq_plog_bc`; idempotent replay writes nothing | `testIdempotentJoinDoesNotDoublePlace` |
| HasReferred only on a used code | set only for `SponsorDecision::REFERRAL` | spillover + auto-assign tests, DB-wide invariant |
| unpaid → no active placed BC | `ContributionGate` before insert; `PlacementService` refuses a BC without a CONFIRMED payment | `testUnpaidMemberCannotGetAnActivePlacedBc`, `testPlacementServiceRefusesAnUnpaidBc` |
| every placement audited | `REFERRAL_ASSIGNED` / `PLACEMENT` / `SPILLOVER` + `placement_log` | all of `PlacementDomainTest` |

### 8.5 Effects on later phases (already built)

- **Phase 4 progression** now also runs for auto-assigned BCs (they have ancestors). `BoardProgressionJob` is pushed whenever the new BC has a parent, not only when a code was used. The full suite (incl. Phase 4 T1–T5) stays green.
- **API contract:** an invalid / inactive referral code is now `400` (was `422`). `openapi.yaml` documents it (`BcCreateBadRequest`). This is a behaviour change after the `api-v1.0` freeze was planned. Phase 5 is not `PASSED` yet, so it lands before the tag; the member web shows the error message from the envelope either way.
- **Audit action rename:** `BC_PLACED` → `PLACEMENT` (plus `REFERRAL_ASSIGNED`, `SPILLOVER`), as the prompt names them.
- **Not done here (later phases per Domain Rules §10.1):** `MatrixId` / matrix split rules and "next open matrix" when a subtree is full (Phase 4), `CommissionService` and `CommissionFallbackPolicy` (Phase 4/5), the real Pay-In gate (Phase 3B), admin config for reject-vs-offer-auto-assign (Phase 5; today an invalid code is always rejected and the message says to leave the code empty).

### 8.6 New open questions

| # | Phase | Question |
|---|---|---|
| Q18 | 4 | Auto-assign fills the **oldest ACTIVE root's** tree breadth-first. When that root reinserts at L9 it stops being ACTIVE and the next-oldest root takes over. Confirm this matches the intended "active matrix", or set `PLACEMENT_ENTRY_BC_UUID`. |
| Q19 | 4 | `PlacementPolicy` may place under a parent that is no longer ACTIVE (e.g. REINSERTED) if it still has an empty slot. The addendum doesn't say whether such nodes stay in the tree. |
| Q20 | scale | Auto-assign reads the tree one level per query from the entry node. With ~1M BCs the deepest level is ~500k rows per join. A stored "next open slot" pointer would fix it when needed. |

## 9. Verification run (2026-12-05)

Re-run of the Phase 3 prompt (`AI_PROMPTS/PHASE_03_Domain_Placement_Referral.md`) against the code built on 2026-12-04.
Every deliverable was already in place (§8); this run checked it, closed two gaps and fixed one fragile test.
No business rule changed, and no API operation was added or changed.

### 9.1 Deliverables → code → tests

| # | Deliverable | Code | Tests |
|---|---|---|---|
| 1 | `ReferralCode` (unique), `ReferredByBcId`, `PlacementParentBcId`, `HasReferred` | `0003` (`uq_bc_referral`), `0034` (`PlacementSponsorBcId`, `PlacementParentBcId` = `UplineBcId`, `placement_log`) | `BoardContributionApiTest`, `PlacementDomainTest` |
| 2 | `ReferralService.resolveSponsor`: valid → sponsor; none → auto-assign (deterministic BFS from the configured entry / oldest root); invalid → 400 | `ReferralService` | `testJoinWithoutReferral…` (2), `testInvalidOrInactiveReferralCodeIs400AndNothingIsWritten` |
| 3 | `PlacementService.place`: direct if < 2, else BFS spillover; never a 3rd child; atomic; no double placement | `PlacementService`, `PlacementPolicy`, placement lock in `BoardContributionService` | `testJoinWithReferralWhenSponsor…` (2), `testNoNodeEverHasMoreThanTwoChildren…`, **`PlacementConcurrencyTest` (4, new)** |
| 4 | Only a paid BC is ACTIVE / placed (`markPaid()` helper in tests; production → payment service) | `ContributionGate` → `PaymentIntentGate` (Phase 3B) / `DeclaredPaymentGate` (local/testing); `tests/Support/MarkPaidContributionGate.php` | `testUnpaidMemberCannotGetAnActivePlacedBc`, `testPlacementServiceRefusesAnUnpaidBc` |
| 5 | Join API: optional `ReferralCode` → pay → create BC + place | `POST /api/v1/board-contributions` (+ Phase 3B `PaymentIntentUuid`) | HTTP evidence steps 3–13 |
| 6 | audit `PLACEMENT`, `REFERRAL_ASSIGNED`, `SPILLOVER` | `PlacementService::writeAudit` | all `PlacementDomainTest`; `placement_tree.txt` audit counts |
| 7 | the five required tests | — | testdox: `evidence/phase3/phpunit_phase3_testdox.txt` |

### 9.2 Gap 1 — real concurrency was not tested → `PlacementConcurrencyTest`

Every placement test ran one request after another, so "atomic; no duplicate placement" was only shown sequentially.
`tests/Integration/Http/PlacementConcurrencyTest.php` starts one PHP process per request (each with its own MySQL
connection, `tests/Support/concurrent-request.php`), releases them at the same instant, and asserts that the requests
really overlapped in time:

- **12 members, same sponsor code, at once** → all 201; the sponsor has exactly 2 direct children; the 12 BCs fill the
  first BFS slots (2, 4, 6 per level) whatever the arrival order; each is placed once; all keep `ReferredByBcId` = sponsor;
  10 spillovers; sponsor `HasReferred = 1`, `TotalPartnersUnder = 12`.
- **One member, same `Idempotency-Key` 6× at once** → one BC, one `contribution_payment`, `TotalContributed` 5000.00 once
  (late duplicates get the replay or a 409 retry answer).
- **10 members without a code, at once** → all auto-assigned under the entry node, BFS-compact, no `ReferredByBcId`,
  entry keeps `HasReferred = 0`.
- Database-wide invariants after each: no node with > 2 children, child and parent pointers agree, one `placement_log` row per BC.

`ApiTestCase::config()` now delegates to `tests/Support/TestConfig.php`, so the worker processes boot with exactly
the same configuration (same values as before).

### 9.3 Gap 2 — the database did not guard the tree → migration `0039_binary_tree_guards.sql`

`LeftChildBcId` / `RightChildBcId` were plain indexes and nothing limited how many rows name the same `UplineBcId`.
The code prevented both; now the database does too (defence in depth, like 0033 for money):

- `UNIQUE uq_bc_left_child`, `UNIQUE uq_bc_right_child` (replace the plain indexes) and `CHECK ck_bc_children_distinct`;
- triggers `trg_bc_tree_guard_insert` / `trg_bc_tree_guard_update`: at most 2 rows per `UplineBcId`; a BC linked under
  one parent on one side only; never its own parent or child.

Additive: no data changes. The pre-check queries are in the file header. Triggers need the migration/owner
account (as for 0021). Test: `PlacementConcurrencyTest::testTheDatabaseRefusesAThirdChildAndADuplicatePlacement`
(6 direct-SQL attacks refused, tree unchanged).

### 9.4 Fragile test fixed — Phase 4 T4 (order-dependent)

`Phase4CriticalTest::testT4…` failed when it ran after `PlacementDomainTest` in the shared test database, which is
kept between runs: `'L2'` instead of `'L1'` for the new BC. This was not a placement bug. T4's network sits inside
an older tree, and the ancestors of that network also reach L9 and reinsert. Their new BCs are placed breadth-first
under the same entry node, sometimes **below** T4's new BC, which then rightly advances.
The assertion now reads "entered at L1 / Bronze-3: still there if nothing sits under it; otherwise every step since
L1 is a `LEVEL_ADVANCED` row". The suite is green in any order. The dev machine (PHPUnit 11) happened to run the
tests in an order that hid this.

### 9.5 Evidence (this run)

`evidence/phase3/phpunit.txt` (274 tests, from-scratch test DB 0001–0039), `phpunit_phase3_testdox.txt` (43 Phase 3
tests), `http_transcript.txt` + `placement_tree.txt` (real HTTP against a fresh `digital_adashe_phase3_evidence`
DB, Phase 1 verify 35/35, 5 DB invariants 0).
