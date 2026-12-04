# PROGRESS.md — Addendum (merge into main PROGRESS.md)

## New / updated phases

| Phase | Name | Status | Passed on |
|------:|------|--------|-----------|
| 3 | Board + Placement + Domain Rules | `NOT STARTED` | — |
| 3B | Pay-In Gate (Paystack/Flutterwave) | `IN PROGRESS` (built 2026-12-04, see PROGRESS.md Phase 3B) | — |
| 4 | Commissions + Reinsertion (Domain Rules) | `NOT STARTED` | — |
| 5B | Vouchers 2FA + Fees + BuyPower Payout | `NOT STARTED` | — |

---

## Phase 3 — extra evidence (Domain Rules)

- [ ] ReferredByBcId vs PlacementParentBcId implemented
- [ ] Max 2 directs enforced
- [ ] Spillover BFS when sponsor full
- [ ] Auto-assign when no Referral ID
- [ ] HasReferred only on real ReferralCode use
- [ ] No BC placed without payment SUCCESS (or test helper documented)
- [ ] Tests: direct, spillover, auto-assign, idempotency, capacity

---

## Phase 3B — Pay-In Gate

- [ ] payment_intent table
- [ ] PayInAdapterInterface + Paystack + Flutterwave
- [ ] Quote shows 5000 + fees
- [ ] Webhook idempotent
- [ ] SUCCESS → BC place; failure → no BC
- [ ] Ledger rows written

---

## Phase 4 — extra evidence (Commissions)

- [ ] L2 = 1250 only if HasReferred=1 — *Phase4CriticalTest T2, T3*
- [ ] Spillover parent without code use ≠ HasReferred — *Phase4CriticalTest T6*
- [ ] Commission fallback when referrer ineligible (no double pay) — *Phase4CriticalTest T7, T8*
- [ ] L9 reinsertion net 370000 + new BC via PlacementService — *Phase4CriticalTest T4*

---

## Phase 5B — Vouchers & Payout

- [ ] 2FA required on voucher generate (user + admin)
- [ ] Code shown once; hash stored
- [ ] Redeem CONTRIBUTION works
- [ ] Block prevents redeem
- [ ] Admin fee settings
- [ ] BuyPower MFB payout adapter (or mock) + webhook path
- [ ] Full ledger for voucher issue/redeem

---

## UI follow-on (Phases 6–7)

- [ ] Member: Pay contribution gate after KYC
- [ ] Member: provider choice + voucher redeem
- [ ] Member: generate voucher + 2FA
- [ ] Admin: fee settings, float wallet, voucher list/block, disburse payout
