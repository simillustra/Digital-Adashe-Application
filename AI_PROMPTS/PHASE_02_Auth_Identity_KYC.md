# PHASE 2 — Auth / Identity / KYC

```text
# TECH (this phase)
- PHP 8.2 API skeleton
- JWT (access + refresh)
- Argon2id passwords
- NotificationService + PhpMailAdapter

# SOURCE OF TRUTH (attached)
- Digital_Adashe_Full_PRD_Database_Schema.docx
- Digital_Adashe_Backend_API_Detailed_Endpoints.docx (Auth + Me)
- Digital_Adashe_Backend_API_First_PRD.docx (notifications)
- PROGRESS.md Phase 2

# DELIVERABLES FOR THIS PHASE
1. Endpoints:
   POST /api/v1/auth/register
   POST /api/v1/auth/login
   POST /api/v1/auth/refresh
   POST /api/v1/auth/logout
   POST /api/v1/auth/password/forgot
   POST /api/v1/auth/password/reset
   GET  /api/v1/auth/me
2. Phone + GovIdNumber unique → 409 on conflict
3. KycStatus defaults PENDING; only admin can VERIFIED/REJECTED (admin routes later)
4. Rate limit login/register/forgot
5. audit_log on register (and password reset if applicable)
6. Notifications: auth.welcome, auth.password_reset (inline HTML via PhpMailAdapter)
7. OpenAPI fragment for these routes
8. PHPUnit: register OK, duplicate phone, login OK/fail, refresh rotation, forgot flow

# DEFINITION OF DONE
- Auth flows work over HTTP
- Argon2id used; no plaintext secrets in responses
- Tests green
- PROGRESS.md Phase 2 gate passable
```
