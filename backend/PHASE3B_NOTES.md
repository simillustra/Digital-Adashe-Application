# Phase 3B — Pay-In gate (Paystack / Flutterwave): design, decisions, open questions

Sources (the only business truth used):
- `docs/Digital_Adashe_Payments_Vouchers_PRD.docx` v1.0 — §1.1, §2.1–§2.4, §3, §5, §6.1, §6.5, §7.1, §9, §10, §12
- `docs/Digital_Adashe_Domain_Rules_Boards_Referral_Placement.docx` v1.0 — §2 (contribution payment gate), §3, §4.1, §6.1, §8
- Database Schema PRD (naming, DECIMAL money, `contribution_payment`), PROGRESS_ADDENDUM.md "Phase 3B"
- Closes **Q15** of `PHASE3_NOTES.md` ("payment is self-declared").

No amount changed: the contribution is 5000.00, `contribution_payment.Amount` is still `CHECK = 5000.00`, and fees are
admin settings that start at 0 (the PRD gives ₦50 / 1.5 % only as *examples*).

## 1. What was built

| Prompt deliverable | Where |
|---|---|
| 1. `payment_intent`; ledger | migration `0035_payment_intent_and_ledger.sql`: `payment_intent` (PRD §6.1 + `ExpiresAt`, `CheckoutUrl`, `FailureReason`), `ledger_entry` (PRD §6.5 "unified ledger_entry table"), `contribution_payment.PaymentIntentId` + methods `CARD`/`USSD`, fee + TTL settings |
| 2. `PayInAdapterInterface` | `src/Application/Payment/PayInAdapterInterface.php` — `getName`, `initiate(PaymentIntent)`, `verify(ref)`, `handleWebhook(payload, headers[, rawBody])`, `supportsMethods()` |
| 3. Adapters | `src/Infrastructure/Payment/PaystackPayInAdapter.php` (card, bank_transfer, ussd), `FlutterwavePayInAdapter.php` (card, bank_transfer); keys from env only |
| 4. Endpoints | `PaymentController` + `PaymentService`: quote, initiate, `GET intents/{uuid}`, `POST intents/{uuid}/verify`, `POST webhooks/payin/{provider}` |
| 5. Quote | `ContributionQuoteService`: `BaseAmount` 5000, `FeeAmount`, `TotalAmount`, `FeeBreakdown[]` (+ `FeeAbsorbed`, providers) |
| 6. On SUCCESS | `PaymentService::settle` (one transaction, under the placement lock): intent SUCCESS → ledger → audit → `payment.received` → `BoardContributionService::createForPayment` (contribution_payment CONFIRMED, BC ACTIVE, `PlacementService`) → intent linked + settlement ledger row → `bc.created` → progression job after commit |
| 7. Unpaid / PENDING | `PaymentIntentGate` is the production `ContributionGate`; no BC row exists until SUCCESS |
| 8. TTL | setting `PAYMENT_INTENT_TTL_MINUTES` (30); lazy expiry on read/verify + `composer payments:expire` |
| 9. Tests | `tests/Integration/Http/PayInApiTest.php` (14), `tests/Unit/Payment/PayInAdaptersTest.php` (5) |

## 2. The flow

```
member (KYC VERIFIED)
  POST /payments/contribution/quote        → 5000 + fees
  POST /payments/contribution/initiate     → payment_intent PENDING (ExpiresAt), adapter → CheckoutUrl
         (ReferralCode, if given, is validated HERE: 400 invalid/inactive, 422 own code — before any money moves)
  … pays on the provider's hosted page (no card data reaches the API, PRD §10) …
provider  POST /webhooks/payin/{provider}  (signature checked)        ┐
member    POST /payments/intents/{uuid}/verify (asks the provider)    ┘→ PaymentService::settle
```

`settle` is the only place a payment becomes SUCCESS. Locks: placement lock (`GET_LOCK`) → `payment_intent` row
(`FOR UPDATE`) → `personal_identity` row, the same order as `POST /board-contributions`, so they cannot deadlock.

| Provider says | Intent is | Result |
|---|---|---|
| SUCCESS, amount + currency match, paid ≤ ExpiresAt | PENDING / EXPIRED | **SUCCESS**: ledger, audit, emails, BC created + placed |
| SUCCESS | SUCCESS | nothing (duplicate webhook / verify) |
| SUCCESS, wrong amount or currency | PENDING / EXPIRED | **FAILED** `AMOUNT_MISMATCH`, `NeedsReview`, no BC |
| SUCCESS, paid after ExpiresAt | PENDING / EXPIRED | **EXPIRED** `PAID_AFTER_EXPIRY`, `NeedsReview`, no BC |
| FAILED | PENDING | **FAILED**, `payment.failed` email, no BC |
| PENDING | any | nothing |
| anything | FAILED / CANCELLED / flagged | nothing |

## 3. Idempotency and "never double-credit" (PRD §1.2, §3.3, §12)

Defence in depth, each layer enough on its own:
1. **Row lock + status check** in `settle`: a second delivery sees `SUCCESS` and returns.
2. **`uq_pin_provider_ref`**: one provider reference maps to one intent.
3. **`uq_le_reference (ReferenceType, ReferenceId, TxnType)`**: one `CONTRIBUTION_PAYIN`, one `FEE`, one
   `CONTRIBUTION_SETTLEMENT` per intent — the database refuses a second credit (tested).
4. **`uq_pin_bc` / `uq_cp_payment_intent`** + `linkBoardContribution … WHERE BoardContributionId IS NULL`: one payment
   funds one BC.
5. **Initiate** is idempotent per `(member, IdempotencyKey)` (`uq_pin_idem`): same request → same intent (200,
   `Idempotent-Replayed`), different request → 409.

## 4. Decisions (security / integrity; no business amounts)

| # | Decision | Why |
|---|---|---|
| P1 | The **BC is created at settlement**, not by the member calling `POST /board-contributions` | PRD §3.2 step 6 and Domain Rules §3 step 5 ("On payment SUCCESS → create Board Contribution + run placement engine"). PENDING therefore means "no BC at all", which is stronger than a `PENDING_PAYMENT` BC |
| P2 | `ReferralCode` is an **optional initiate field** (additive to the PRD body `{Provider, Method?, IdempotencyKey}`) | Domain Rules §3: the referral is chosen at join, before paying; §4.1 rejects an invalid code with a clear error — doing it at initiate means the member is told **before** paying. Stored in `MetadataJson` |
| P3 | If the BC cannot be created at settlement (KYC revoked, referrer no longer ACTIVE, no eligible slot), the **payment stays SUCCESS** and only the BC part rolls back (savepoint, audit `PAYMENT_BC_DEFERRED`). The member finishes with `POST /board-contributions { PaymentIntentUuid }` | The money was collected and must not be lost; Domain Rules §4.1 forbids silently re-assigning the sponsor. The member's own call is their consent. The paid amount sits on their ledger (balance 5000) until applied |
| P4 | `POST /board-contributions` stays, but in production it only **consumes a SUCCESS intent** without a BC (`PaymentIntentGate`). `PaymentMethod` is now optional when `PaymentIntentUuid` is sent | Keeps the api-v1.0 route (additive change) and gives P3 a way to finish |
| P5 | The Phase 3 stub (`DeclaredPaymentGate`) is selectable with `PAYMENT_GATE=DECLARED` **only** when `APP_ENV` is `local`/`testing`; `Application` refuses it otherwise and `check:production` FAILs it | The member web (Phase 7) still sends CASH until the pay screen exists (UI follow-on), and the Phase 3–9 tests whose subject is not payment keep working. `PayInApiTest` and the evidence run use the production gate |
| P6 | `contribution_payment.Status` = `CONFIRMED` is the prompt's "PAID" | Schema PRD enum is `PENDING / CONFIRMED / FAILED`; no new status invented. `PaymentMethod` = `CARD` / `BANK_TRANSFER` / `USSD` from the intent's method |
| P7 | Ledger = new **`ledger_entry`** table (PRD §6.5 shape), not new types in `wallet_transaction` | A pay-in is not wallet money: putting it in `wallet_transaction` would move `personal_identity.WalletBalance` and its CHECKs. Rows per paid contribution: `CREDIT CONTRIBUTION_PAYIN` (Total; Fee; Net 5000) → `DEBIT FEE` (if > 0) → `DEBIT CONTRIBUTION_SETTLEMENT` 5000 ⇒ member balance back to 0 |
| P8 | Email `bc.created` is sent for the PRD's `board.created` | API-First PRD §2.6 already names the "Board Contribution activated" event `bc.created`; one template, one name. `payment.received` and `payment.failed` are new templates |
| P9 | Expiry: an intent counts as paid only if the provider's **paid-at ≤ ExpiresAt**, whatever our row says | "expired ≠ paid" (prompt §8) without losing a member who paid in time while the webhook was late. Money collected after expiry is flagged `NeedsReview` for the Treasurer (no automatic refund: Phase 5B payouts) |
| P10 | Webhooks: Paystack HMAC-SHA512 of the **raw** body with the secret key; Flutterwave `verif-hash` (or `flutterwave-signature` HMAC-SHA256) **and** a server-side re-verify via the API | Provider documentation; Flutterwave's hash is a static shared secret, so its webhook is never trusted alone. Invalid signature → 401 + audit `PAYMENT_WEBHOOK_REJECTED` |
| P11 | `verify` never accepts a status from the client; it calls `adapter->verify()` | PRD §7.1 "client-side confirm poll" must not become a way to self-confirm |
| P12 | Provider down at initiate → intent `FAILED` (`PROVIDER_ERROR`), 503 | The provider call is outside the DB transaction so a slow provider never holds locks |
| P13 | An email is required to initiate (422) | Both providers require a customer email for hosted checkout |
| P14 | Fee settings are validated on `PATCH /admin/settings/{key}` (amount ≥ 0, percent 0–100, `true/false`, TTL 5–1440) | A quote must never show a malformed amount. The dedicated `GET/PATCH /admin/settings/fees` (PRD §7.5) is Phase 5B |
| P15 | Rate limits: initiate 10/min per member; webhooks `RATE_LIMIT_WEBHOOK_PER_MINUTE` (300) per IP | PRD §10 "Rate limit … initiate" |
| P16 | `SimulatedPayInTransport` (src) stands in for both sandboxes; only with `APP_ENV` local/testing | Tests and the HTTP evidence run need no keys or network; `check:production` FAILs `PAYIN_HTTP_SIMULATOR` |

## 5. New audit actions

`PAYMENT_INITIATED` (member) · `PAYMENT_SUCCEEDED` (SYSTEM for webhook, MEMBER for verify) · `PAYMENT_FAILED` ·
`PAYMENT_EXPIRED` · `PAYMENT_AMOUNT_MISMATCH` · `PAYMENT_RECEIVED_AFTER_EXPIRY` · `PAYMENT_BC_DEFERRED` ·
`PAYMENT_WEBHOOK_REJECTED`. The BC part keeps `BC_CREATED` (now with `PaymentIntentId`), `PLACEMENT`,
`REFERRAL_ASSIGNED`, `SPILLOVER`. `AuditCoverageTest` covers the three new state-changing routes; `quote` is a
read-only POST and is listed as such.

## 6. Not in this phase

- `POST /payments/contribution/voucher`, `VoucherPayInAdapter`, vouchers + 2FA, fee admin screen/API, float wallet,
  payouts / BuyPower — **Phase 5B** (PRD §12.1 mapping, PROGRESS_ADDENDUM).
- Member-web "Pay contribution" screen and admin "payment intents monitor" — **UI follow-on (Phases 6–7)**.
- Automatic refunds of `NeedsReview` intents — needs the payout adapters (5B).

## 7. Open questions

| # | Phase | Question |
|---|---|---|
| Q21 | 5B / ops | Money collected but refused (`AMOUNT_MISMATCH`, `PAID_AFTER_EXPIRY`) is flagged `NeedsReview` only. Who refunds it, and through which rail? (PRD §3.3 says only "do not create BC".) |
| Q22 | product | Should a member be allowed several PENDING contribution intents at once? Today yes (each paid one creates one BC — the Proposal allows several BCs per person). A limit would be a product rule. |
| Q23 | product | Default provider / fallback order (PRD §2.4 "Paystack primary, Flutterwave fallback") is not automated: the member picks `Provider`. Admin enable/disable is by env keys until the 5B admin settings. |
| Q24 | 7 | When the member web gets the pay screen, `PAYMENT_GATE=DECLARED` can be removed from local `.env` files; the stub could then be deleted. |
| Q15 | — | **Closed.** A BC now needs a provider-confirmed payment (`PaymentIntentGate`). |
