# PHASE 4 (UPDATED) — Progression, Commissions, Reinsertion

Use with GLOBAL block. Requires Phase 3 placement fields (ReferredBy vs PlacementParent, HasReferred).

```text
# TECH (this phase)
- CommissionService + progression + reinsertion
- payout_ledger; optional payout_instruction stub

# SOURCE OF TRUTH (attached)
- Digital_Adashe_Domain_Rules_Boards_Referral_Placement.docx
- Digital_Adashe_Full_PRD_Database_Schema.docx
- Digital_Adashe_Backend_API_First_PRD.docx
- PROGRESS.md Phase 4

# DELIVERABLES
1. Level advance uses exact amounts (fn_GetPayoutAmount or equivalent)
2. L2: pay 1250 ONLY if HasReferred=1 on advancing BC; else 0
3. HasReferred set only when someone joined using that BC’s ReferralCode (not mere spillover parent)
4. CommissionService.onLevelAdvance:
   - If direct referrer ineligible → CommissionFallbackPolicy (upline | surplus/risk fund) — no double pay
5. L9 reinsertion automated:
   - Gross 375000, fee 5000, net 370000 wallet
   - Old BC → REINSERTED; new BC entry level; CycleNumber+1; HasReferred preserved
   - New BC placed via PlacementService
6. Notifications: board.graduated, payout.credited, reinsertion.completed
7. CRITICAL TESTS T1–T5 from original Phase 4 plus:
   - Spillover parent without ReferralCode use does not get HasReferred
   - Ineligible referrer fallback fires once

# DEFINITION OF DONE
- tests/REPORT.md shows T1–T5 + new cases green
- Domain Rules invariants held
- Do not open UI phases until this passes
```
