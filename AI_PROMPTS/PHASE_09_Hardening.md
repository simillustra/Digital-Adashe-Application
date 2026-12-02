# PHASE 9 — Hardening / E2E / Security

```text
# TECH (this phase)
- E2E harness (API-level acceptable)
- Security review artifacts
- Production config hygiene

# SOURCE OF TRUTH (attached)
- All prior PRDs as needed
- PROGRESS.md Phase 9
- openapi.yaml (frozen)

# DELIVERABLES FOR THIS PHASE
1. E2E: admin KYC → member creates BC → advance to L9 → reinsertion → assert wallet +370000 and new BC
2. Expanded IDOR suite
3. Rate limits verified on auth
4. Role matrix verified (KYC, mark-paid, force-advance, settings)
5. audit_log present for money, KYC, force-advance, role changes
6. Indexes / migration review notes
7. /api/docs disabled or protected in production config
8. Runbooks: migrate, deploy, rotate JWT, mail config
9. SECURITY_REPORT.md (no open criticals)
10. E2E_REPORT.md (pass)

# DEFINITION OF DONE
- E2E_REPORT.md and SECURITY_REPORT.md both pass
- PROGRESS.md Phase 9 gate passable
- MVP ready for controlled pilot
```
