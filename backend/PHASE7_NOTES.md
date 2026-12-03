# Phase 7 — Backend additions for the member web

The member web (Phase 7) needs member endpoints that the PRD catalogue lists but no earlier phase delivered
(PHASE5_NOTES "Member read endpoints"). They were added on 2026-12-03 **before** any UI, with tests, as an
**additive** change to the frozen contract. The programme owner approved this, and the decisions in §2.

## 1. What was added (contract `1.1.0` = `api-v1.0` + 15 operations)

| Operation | Source | Notes |
|---|---|---|
| `GET /me` | API-First PRD §4 catalogue; fields from Web PRD §7.9 | `Me` fields + next of kin + bank + `GovIdType`. The ID number is never returned, only `GovIdNumberLast4`. |
| `PATCH /me` | API-First PRD §4 catalogue; Web PRD §7.9 | See the rules below. |
| `POST /me/password` | Owner decision (§2) | Mirrors `POST /admin/auth/password`. |
| `GET /me/wallet` | Detailed Endpoints PRD §3 | `Balance` = `personal_identity.WalletBalance`. `TotalCredited` / `TotalWithdrawn` = sum of credits / debits in `wallet_transaction`. |
| `GET /me/wallet/transactions` | Detailed Endpoints PRD §3 | Filter `type`; newest first. |
| `GET /me/payouts` | Detailed Endpoints PRD §3 | Filter `status`. Amounts exactly as stored in `payout_ledger`. |
| `GET /me/notifications` | Detailed Endpoints PRD §3 | Filter `unread_only`. Adds `meta.unread` (bell badge) and `TemplateKey` (so a notification can link to its screen). |
| `POST /me/notifications/{id}/read` | Detailed Endpoints PRD §3 | Idempotent. Another member's notification answers 404, the same as a missing one. |
| `POST /me/notifications/read-all` | Web PRD §7.8 "mark all read" | |
| `GET /board-contributions/{uuid}/tree` | Detailed Endpoints PRD §4 | See below. |
| `GET /board-contributions/{uuid}/history` | Detailed Endpoints PRD §4 | See below. |
| `GET /board-contributions/{uuid}/referrals` | Detailed Endpoints PRD §4 | See §3. |
| `GET /me/benefits`, `GET` + `POST /me/benefit-claims` | Owner decision (§2) | |

**`PATCH /me`**
- Partial update: send only the fields that change.
- FullName, Phone and GovId are read-only. Unknown fields are ignored, never mass-assigned.
- The three bank fields form one set: send all three, or all three as null to clear them.
- Account number: 6–20 digits. That is the column size; no bank format appears in any PRD.
- An email already used by another member → 409.
- Audited `PROFILE_UPDATED` with old and new values; the account number is masked to its last 4 digits.
- Nothing is written or audited when nothing changes.

**`POST /me/password`**
- Body: `CurrentPassword` + `Password` + `PasswordConfirmation`, with the register policy.
- A wrong current password → 422, audited `PASSWORD_CHANGE_FAILED`.
- Every other session is revoked and the current one stays. Audited `PASSWORD_CHANGED`.
- Rate limit: 10/min per member.

**`GET /board-contributions/{uuid}/tree`**
- `depth` 1–4, default 2.
- Nodes carry the PRD fields plus `MemberName`, `BoardName`, `Status`, `ContributionStatus`, `ReinsertionStatus`, `TotalPartnersUnder`, `Side` and `IsYou`.

**`GET /board-contributions/{uuid}/history`**
- Events: `CREATED`, `LEVEL_ADVANCED` (from the `LEVEL_ADVANCED` audit rows of `sp_AdvanceBoardLevel`), `PAYOUT_CALCULATED`, `PAYOUT_PAID`, `REINSERTED`.
- Each payout is listed right after the level change that created it. The procedure inserts the ledger row a few ms before the audit row, so they are linked through `PayoutLedgerId`.

Rules for every new operation:
- All are member routes (`BearerAuth`).
- Another member's BC, notification or claim answers exactly like a missing one (404).
- Staff tokens get 401.
- Every state change writes `audit_log`.
- Nothing computes money: every amount is read as stored.

**Migration `0032_auth_session_password_changed.sql`**
- Adds `PASSWORD_CHANGED` to the `auth_session.RevokedReason` CHECK list.
- `admin_session` already had it.
- Widening the list is additive: existing rows still pass.

**Contract housekeeping**
- `info.version` and `/health` version: 1.0.0 → **1.1.0**.
- Three YAML defects from Phase 5 were repaired. Unquoted colons had produced junk keys in `Me`, in `TokenPair` and in the forgot-password example. These were text only: no field, type or required list changed.
- `evidence/phase7/openapi_additive_check.txt` proves it: 52 → 67 operations, 0 removed, every v1.0 schema keeps its required list, type and properties.

## 2. Owner decisions (2026-12-03) — no PRD defines these

| Question | Decision |
|---|---|
| Member endpoints missing from `api-v1.0` | Add the PRD-defined ones first, additively, with tests, then build the UI. |
| Benefits list / claim (Q21: no member endpoint in any PRD) | `GET /me/benefits` (active items), `GET` / `POST /me/benefit-claims`. A claim needs **KYC VERIFIED** (403, same gate as creating a BC) and an existing, active item (422). It is created `SUBMITTED`. Stock is **not** reserved: staff check and take it at FULFILLED (Phase 5). Quantity 1–1000 (input bound only). Audited `BENEFIT_CLAIM_SUBMITTED`. |
| Change password from the profile | Mirror the admin endpoint (`POST /me/password`). |

## 3. Referrals and the L2 bonus (open question Q2 still applies)

`referral_event.BonusPaid` is never set by any PRD procedure (PHASE1/PHASE4 Q2). The items of
`GET …/referrals` carry `BonusAmount` / `BonusPaid` **as stored**, because the PRD shows those fields.

The bonus a BC really earns is ONE L2 payout of 1250, and only if HasReferred = 1. It is reported in
`meta.referral_bonus`, which is that payout ledger row, and `meta.has_referred`. The member web shows only these.

## 4. Tests

`tests/Integration/Http/MemberApiTest.php` (12 tests) covers:
- L2 with referral → 1250 visible, credited once; L2 without referral → no payout.
- L9 → payout gross 375000, fee 5000, net 370000 PAID; wallet 370000; `COMPLETED_AND_REINSERTED`; history ends `REINSERTED` → the cycle-2 BC.
- Profile, password, notifications, benefits.
- IDOR (tree / history / referrals answer like a missing BC).
- Every member route rejects anonymous and staff tokens; a suspended member is locked out.

`OpenApiContractTest` now also checks that every `api-v1.0` operation is still documented and routed, and that every new route needs a member token.
Full suite: **201 tests OK** (sandbox).

## 5. Running the member web's e2e against `composer serve`

The suite signs the same members in many times a minute. For that run only, raise the limits in `.env`:
- `RATE_LIMIT_AUTH_PER_MINUTE=200`
- `RATE_LIMIT_API_PER_MINUTE=1000`

Then set `PASSWORD_RESET_URL=http://localhost:4300/reset-password`, so emailed reset links open the member web.
