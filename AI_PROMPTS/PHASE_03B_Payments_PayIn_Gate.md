# PHASE 3B — Contribution Pay-In Gate + PayIn Adapters

Use with GLOBAL block from MASTER_PROMPT.md.
Run after or tightly with Phase 3. BC must not activate without payment SUCCESS.

```text
# TECH (this phase)
- PayInAdapterInterface
- PaystackPayInAdapter, FlutterwavePayInAdapter (sandbox keys via env)
- payment_intent table + wallet/ledger entries
- Webhooks with signature verification

# SOURCE OF TRUTH (attached)
- Digital_Adashe_Payments_Vouchers_PRD.docx
- Digital_Adashe_Domain_Rules_Boards_Referral_Placement.docx (§ contribution payment gate)
- Database Schema PRD (extend migrations)
- PROGRESS addendum

# DELIVERABLES
1. Tables: payment_intent; extend wallet_transaction / ledger_entry
2. PayInAdapterInterface:
   initiate(PaymentIntent), verify(ref), handleWebhook(payload, headers), supportsMethods()
3. Adapters: Paystack + Flutterwave (card + bank_transfer at minimum)
4. Endpoints:
   POST /api/v1/payments/contribution/quote
   POST /api/v1/payments/contribution/initiate  { Provider, Method?, IdempotencyKey }
   GET  /api/v1/payments/intents/{uuid}
   POST /api/v1/payments/intents/{uuid}/verify
   POST /api/v1/webhooks/payin/{provider}
5. Quote includes BaseAmount (5000), FeeAmount (from admin fee settings), TotalAmount, FeeBreakdown
6. On webhook/verify SUCCESS:
   - payment_intent → SUCCESS (idempotent)
   - contribution_payment PAID
   - create/activate BC + run PlacementService
   - ledger CREDIT/DEBIT rows
   - notifications payment.received, board.created
7. Unpaid / PENDING: no active placed BC
8. Intent expiry TTL configurable; expired ≠ paid
9. Tests: quote fees; initiate; simulated webhook once; duplicate webhook no double BC; unpaid blocked from place

# DEFINITION OF DONE
- End-to-end: VERIFIED user → pay (simulated) → BC placed
- Idempotent webhooks
- Secrets only in env
- PROGRESS evidence updated
```
