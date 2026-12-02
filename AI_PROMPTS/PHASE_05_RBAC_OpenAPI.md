# PHASE 5 — RBAC + OpenAPI Freeze

```text
# TECH (this phase)
- Full admin API surface
- Role middleware
- Single OpenAPI 3.1 file + Swagger UI

# SOURCE OF TRUTH (attached)
- Digital_Adashe_Backend_API_Detailed_Endpoints.docx (all Admin sections)
- Digital_Adashe_Admin_Web_PRD.docx (roles matrix)
- Digital_Adashe_Backend_API_First_PRD.docx
- PROGRESS.md Phase 5

# DELIVERABLES FOR THIS PHASE
1. Roles enforced: SUPER_ADMIN, CEO, NETWORK_ADMIN, IDENTITY_OFFICER, TREASURER, RISK_MANAGER, MEMBER_WELFARE
2. Admin identities list/detail + PATCH kyc (VERIFIED/REJECTED) + notifications
3. GET /api/v1/admin/dashboard
4. Matrices list/detail (read); force-advance with mandatory reason + audit
5. Risk fund + claims; benefits + benefit claims; security incidents (basic)
6. Staff users + role assignment (Super Admin)
7. GET /api/v1/admin/audit-logs (filters)
8. GET /api/v1/health
9. IDOR: member A cannot read member B’s BC → 403/404
10. Member cannot mark-paid or KYC-admin
11. Single openapi.yaml covering ALL /api/v1 routes; Swagger UI at /api/docs (dev)
12. Git tag api-v1.0

# DEFINITION OF DONE
- openapi.yaml loads in Swagger UI
- IDOR + role tests green
- Tag api-v1.0 created
- PROGRESS.md Phase 5 gate passable
- API is now FROZEN (additive only)
```
