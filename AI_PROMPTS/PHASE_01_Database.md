# PHASE 1 — Database

```text
# TECH (this phase)
- MySQL 8
- Migrations + seeds only (no HTTP API)

# SOURCE OF TRUTH (attached)
- Digital_Adashe_Full_PRD_Database_Schema.docx
- PROGRESS.md Phase 1

# DELIVERABLES FOR THIS PHASE
1. Migrations for ALL PRD tables (personal_identity, board_contribution, board_matrix, payout_ledger, referral_event, reinsertion_log, wallet_transaction, contribution_payment, admin_user, risk_fund_ledger, risk_claim, benefit_item, benefit_claim, security_incident, audit_log, notification, system_setting, …)
2. Indexes as specified
3. Views: v_member_dashboard, v_board_contribution_status, v_network_summary, v_payout_summary, v_referral_eligibility, v_risk_fund_balance, v_admin_dashboard_kpis
4. Functions: fn_GetPayoutAmount, fn_GetMinPartnersForLevel, fn_GetBoardName
5. Procedures (full or documented stubs): sp_CreatePersonalIdentity, sp_CreateBoardContribution, sp_AdvanceBoardLevel, sp_ProcessReinsertion, sp_RecordPayoutPaid, sp_PlaceInMatrix, sp_AllocateSurplusToRiskFund
6. Seed system_setting: contribution 5000, reinsertion 5000, all level payouts, referral 1250
7. Verification script proving fn_GetPayoutAmount('L9') = 375000.00 and L2 = 1250.00
8. README: migrate + seed

# DEFINITION OF DONE
- All core tables + views exist
- Payout function returns exact PRD amounts
- Seeds applied
- PROGRESS.md Phase 1 gate passable
```
