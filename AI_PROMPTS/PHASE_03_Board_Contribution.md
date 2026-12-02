# PHASE 3 — Board Contribution + Placement

```text
# TECH (this phase)
- Domain services / procedures for BC create + placement
- Idempotency-Key on POST

# SOURCE OF TRUTH (attached)
- Digital_Adashe_Full_PRD_Database_Schema.docx
- Digital_Adashe_Backend_API_Detailed_Endpoints.docx (Board Contributions)
- Digital_Adashe_Backend_API_First_PRD.docx
- PROGRESS.md Phase 3

# DELIVERABLES FOR THIS PHASE
1. Endpoints:
   POST /api/v1/board-contributions
   GET  /api/v1/board-contributions/{uuid}
   GET  /api/v1/board-contributions/{uuid}/status
   GET  /api/v1/me/board-contributions
2. Only KycStatus=VERIFIED may create BC → else 403
3. ContributionAmount always 5000; unique ReferralCode
4. Optional referrer code → HasReferred=1 on referrer + referral_event
5. Placement under referrer if <2 children, else spill (document algorithm; implement sp_PlaceInMatrix or equivalent)
6. contribution_payment row; update personal_identity.TotalContributed
7. audit_log BC_CREATED
8. Tests: unverified blocked, create OK, referral side-effects, idempotent replay

# DEFINITION OF DONE
- Status endpoint returns ContributionStatus + ReinsertionStatus fields
- Tests green
- PROGRESS.md Phase 3 gate passable
```
