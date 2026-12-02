# PHASE 4 — Progression / Payouts / Reinsertion (HARD GATE)

```text
# TECH (this phase)
- Progression engine, payout_ledger, reinsertion, wallet credits
- Admin payout endpoints (Super Admin minimum)

# SOURCE OF TRUTH (attached)
- Digital_Adashe_Full_PRD_Database_Schema.docx
- Digital_Adashe_Backend_API_First_PRD.docx
- Digital_Adashe_Backend_API_Detailed_Endpoints.docx (payouts)
- Digital_Adashe_Investment_Development_Proposal.docx (unit economics reference)
- PROGRESS.md Phase 4

# DELIVERABLES FOR THIS PHASE
1. Behaviour equivalent to:
   sp_AdvanceBoardLevel, sp_ProcessReinsertion, sp_RecordPayoutPaid
   fn_GetPayoutAmount / min partners per level
2. L2 pays 1250 ONLY if HasReferred=1; else 0 at L2
3. L9: gross 375000, fee 5000, net 370000 to wallet; old BC → REINSERTED; new BC at L1/Bronze-3, CycleNumber+1; HasReferred preserved; reinsertion_log + contribution_payment REINSERTION_CREDIT
4. Payout statuses: CALCULATED → READY → PAID
5. POST /api/v1/admin/payouts/batch-run
   POST /api/v1/admin/payouts/{id}/mark-paid
6. Notifications: board.graduated, payout.credited, reinsertion.completed
7. audit_log on advance, reinsertion, mark-paid

# CRITICAL TESTS (all must pass and be reported)
- T1: Advance pays L3 = 7500
- T2: L2 + HasReferred=0 → no bonus
- T3: L2 + HasReferred=1 → 1250
- T4: L9 reinsertion → wallet +370000, new BC exists, old REINSERTED
- T5: mark-paid rejects non-READY / safe replay

# DEFINITION OF DONE
- tests/REPORT.md (or CI log) shows T1–T5 green with exact amounts
- No UI
- PROGRESS.md Phase 4 gate passable — DO NOT proceed without T4
```
