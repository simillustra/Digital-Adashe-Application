# Phase 3 — Board Contribution + Placement: algorithm, decisions, open questions

Sources:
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
3. **Referral code (optional).** It must exist (else 422), must not be the member's own (422), and the referrer BC must be ACTIVE (422).
4. **Bank reference.** A `BANK_TRANSFER` reference already used by a non-FAILED payment → 409 (D3).
5. **Insert the BC:** L1 / Bronze-3, 5000.00, `ContributionStatus = RECEIVED`, `Status = ACTIVE`, with a new unique 10-character `ReferralCode`.
6. **Payment.** Insert a `contribution_payment` row (5000.00, CONFIRMED).
7. **Referral side effects.** Referrer `HasReferred = 1`, plus a `referral_event` row (1250.00, `BonusPaid = 0`).
8. **Totals.** `personal_identity.TotalContributed += 5000.00`.
9. **Audit** `BC_CREATED` (MEMBER actor, IP, User-Agent).
10. **Placement** (§3). Fill the slot, add +1 to `TotalPartnersUnder` on every ancestor, then **audit** `BC_PLACED`.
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
- **No referral code:** the BC becomes a **root** with no upline. This is the behaviour of `sp_PlaceInMatrix(new, NULL)` in the Schema PRD. See Q13.
- **Writing the slot:** `UPDATE … SET LeftChildBcId = ? WHERE Id = ? AND LeftChildBcId IS NULL`, so the slot is only taken if it is still empty. Then `UplineBcId` is set on the new BC.
- **TotalPartnersUnder:** +1 on every ancestor, found with a recursive CTE. It counts **all** descendants in the tree (Q16).
- **Concurrency:** placements are serialised with a MySQL named lock (`GET_LOCK('adashe.bc_placement')`), taken **before** any row lock so lock ordering cannot deadlock.
  - Creates without a referral code don't need it.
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
| D6 | Unknown referral code → 422 `VALIDATION_ERROR` (not 404) | It is a bad input field, not a missing resource |
| D7 | Another member's BC → 404, not 403 | Prevents probing which BC ids exist |
| D8 | Referral codes: CSPRNG, 10 characters from `A–Z 2–9` without 0/O/1/I/L | PRD examples are 10 characters. Codes are read aloud and typed; the PRD procedure's `UUID()`-based codes are time-ordered and guessable |
| D9 | Body fields `ContributionAmount`, `CurrentLevel`, `HasReferred`… are ignored | Mass-assignment safety (tested) |
| D10 | `bc.created` email sent on create | API-First PRD §2.6: "Board Contribution activated" |

New migrations (additive): **0027** `idempotency_key`; **0028** index `contribution_payment(PaymentMethod, PaymentReference)`.

## 6. Open questions (decide before the phase named)

| # | Phase | Question |
|---|---|---|
| **Q15** | **now / 5** | **Payment is self-declared.** The PRDs say "payment must be confirmed", but no PRD defines who confirms it. The API follows `sp_CreateBoardContribution`, which marks the payment `CONFIRMED` and the BC `ACTIVE` at once, based only on the member's own `PaymentMethod` / `PaymentReference`. AI-Native REQ-BC-001 mentions "manual confirmation or bank-transfer webhook". Should BCs start as `PENDING_PAYMENT` until a Treasurer confirms them (an admin endpoint in Phase 5), or does a webhook verify the transfer? **This is the biggest financial risk in the current design.** |
| **Q13** | **now / 4** | **Where do BCs without a referral code go?** Today: a new root (as the PRD procedure does). Then they only grow if their owner refers people, so organic members may never progress. Alternatives: a cooperative-owned root with global breadth-first spill, or spill under the oldest open tree. Business decision needed. |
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
