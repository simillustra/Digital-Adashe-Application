# PHASE 3 (UPDATED) — Board Contribution + Placement + Domain Rules

Use with GLOBAL block from MASTER_PROMPT.md.

```text
# TECH (this phase)
- PHP domain services for placement and referral resolution
- Payment SUCCESS gate before BC activation (stub OK if payments phase not done: accept a Paid flag for tests)
- Max 2 direct children; spillover BFS; optional + auto referral

# SOURCE OF TRUTH (attached)
- Digital_Adashe_Domain_Rules_Boards_Referral_Placement.docx
- Digital_Adashe_Full_PRD_Database_Schema.docx
- Digital_Adashe_Backend_API_Detailed_Endpoints.docx (board contributions)
- PROGRESS.md

# DELIVERABLES
1. Fields on board_contribution (or equivalent):
   - ReferralCode (unique)
   - ReferredByBcId (nullable) — marketing referral / HasReferred credit
   - PlacementParentBcId (nullable) — tree parent after spillover
   - HasReferred (0/1)
2. ReferralService.resolveSponsor(optionalReferralCode):
   - Valid code → sponsor candidate
   - Missing code → auto-assign next open slot by placement rules (deterministic BFS from configured root/entry)
   - Invalid code → 400 with clear error (no silent swap unless config says offer auto-assign)
3. PlacementService.place(newBcId, sponsorDecision):
   - If sponsor has <2 directs → place as direct child
   - If sponsor has 2 directs → spillover BFS under sponsor’s downlines to next open slot
   - NEVER allow 3rd direct child
   - Atomic transaction; no duplicate placement
4. Contribution gate: BC is only ACTIVE/placed after contribution payment SUCCESS
   (If Pay-In not built yet: Integration test helper markPaid(); production path must call payment service)
5. Join/register flow API:
   - Accept optional ReferralCode
   - After pay → create BC + place
6. audit_log: PLACEMENT, REFERRAL_ASSIGNED, SPILLOVER
7. Tests:
   - Join with referral, sponsor has room → direct under sponsor; ReferredByBcId set; HasReferred=1 on sponsor
   - Join with referral, sponsor full → spillover; PlacementParent may differ from ReferredBy
   - Join without referral → auto-assign; capacity never exceeded
   - Idempotent join/pay does not double-place
   - Node never has >2 children

# DEFINITION OF DONE
- All placement tests green
- Spillover and auto-assign documented in code comments
- Domain Rules invariants held
- Update PROGRESS.md Phase 3 evidence
```
