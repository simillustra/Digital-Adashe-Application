# PHASE 5B — Vouchers (2FA), Fees Admin, Payout Adapters (BuyPower MFB)

Use with GLOBAL block. Prefer after Phase 5 RBAC so admin fee/float routes are protected.

```text
# TECH (this phase)
- Voucher tables + 2FA challenge
- PayoutAdapterInterface + BuyPowerMfbPayoutAdapter
- VoucherPayInAdapter for contribution/top-up
- Admin fee settings + admin float wallet

# SOURCE OF TRUTH (attached)
- Digital_Adashe_Payments_Vouchers_PRD.docx
- Digital_Adashe_Domain_Rules_Boards_Referral_Placement.docx
- Admin roles from Admin Web / API PRDs
- PROGRESS addendum

# DELIVERABLES
1. Tables: voucher, voucher_redemption, payout_instruction, admin_float_wallet (or ledger owner ADMIN_FLOAT)
2. Voucher generate:
   POST /api/v1/vouchers/generate → PENDING_2FA + ChallengeId
   POST /api/v1/vouchers/generate/confirm { ChallengeId, Otp } → ACTIVE + Code once
   - 2FA required for member and admin
   - Debit SourceWallet (ADMIN float or USER wallet): FaceValue + fee if FeeBorneBy=ISSUER
   - Store CodeHash + CodeLast4 only
3. Redeem:
   POST /api/v1/vouchers/redeem { Code, Purpose: CONTRIBUTION|WALLET_TOPUP }
   - CONTRIBUTION path runs same success path as pay-in (BC place if due)
4. Block:
   POST /api/v1/vouchers/{uuid}/block { Reason }
5. Fees:
   GET/PATCH /api/v1/admin/settings/fees
   - contribution_processing_fee_fixed/percent
   - voucher_issuance_fee_fixed/percent
   - payout_transfer_fee_fixed
6. PayoutAdapterInterface + BuyPowerMfbPayoutAdapter
   POST /api/v1/admin/payouts/{id}/disburse
   Webhook: POST /api/v1/webhooks/payout/{provider}
7. All movements in wallet_transaction/ledger with TxnType
8. Notifications: voucher.generated, voucher.redeemed, voucher.blocked, payout.disbursed/failed
9. Tests:
   - Generate without OTP stays PENDING_2FA; no debit
   - Confirm → ACTIVE; wallet debited; code once
   - Redeem contribution → payment success path
   - Blocked code cannot redeem
   - BuyPower disburse status path (mock HTTP OK)

# DEFINITION OF DONE
- Voucher lifecycle tests green
- Contribution can be paid by voucher
- Ledger complete for issue/redeem/pay-in/payout
- openapi.yaml updated (additive)
- PROGRESS evidence updated
```
