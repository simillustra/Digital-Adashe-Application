# Role matrix — every admin route × every role (generated 2026-12-03 12:17 UTC, sandbox run)

✔ = role holds the permission (any status but 401/403 is a pass: 200/201, or 404/422 for the dummy target); ✖ = refused (must be 403). Member tokens and no token → 401 on every route.

| Route | SUPER_ADMIN | CEO | NETWORK_ADMIN | IDENTITY_OFFICER | TREASURER | RISK_MANAGER | MEMBER_WELFARE |
|---|---|---|---|---|---|---|---|
| GET /api/v1/admin/personal-identities (`identity.read`) | ✔ 200 | ✔ 200 | ✖ 403 | ✔ 200 | ✖ 403 | ✖ 403 | ✖ 403 |
| GET /api/v1/admin/personal-identities/{uuid} (`identity.read`) | ✔ 404 | ✔ 404 | ✖ 403 | ✔ 404 | ✖ 403 | ✖ 403 | ✖ 403 |
| PATCH /api/v1/admin/personal-identities/{uuid}/kyc (`identity.kyc.approve`) | ✔ 422 | ✔ 422 | ✖ 403 | ✔ 422 | ✖ 403 | ✖ 403 | ✖ 403 |
| PATCH /api/v1/admin/personal-identities/{uuid}/status (`identity.status.write`) | ✔ 422 | ✔ 422 | ✖ 403 | ✔ 422 | ✖ 403 | ✖ 403 | ✖ 403 |
| GET /api/v1/admin/dashboard (`dashboard.read`) | ✔ 200 | ✔ 200 | ✔ 200 | ✖ 403 | ✔ 200 | ✖ 403 | ✖ 403 |
| GET /api/v1/admin/board-contributions (`network.read`) | ✔ 200 | ✔ 200 | ✔ 200 | ✖ 403 | ✖ 403 | ✖ 403 | ✖ 403 |
| GET /api/v1/admin/board-contributions/{uuid} (`network.read`) | ✔ 404 | ✔ 404 | ✔ 404 | ✖ 403 | ✖ 403 | ✖ 403 | ✖ 403 |
| POST /api/v1/admin/board-contributions/{uuid}/force-advance (`network.force_advance`) | ✔ 422 | ✖ 403 | ✔ 422 | ✖ 403 | ✖ 403 | ✖ 403 | ✖ 403 |
| GET /api/v1/admin/matrices (`network.read`) | ✔ 200 | ✔ 200 | ✔ 200 | ✖ 403 | ✖ 403 | ✖ 403 | ✖ 403 |
| GET /api/v1/admin/matrices/{uuid} (`network.read`) | ✔ 404 | ✔ 404 | ✔ 404 | ✖ 403 | ✖ 403 | ✖ 403 | ✖ 403 |
| GET /api/v1/admin/payouts (`payout.read`) | ✔ 200 | ✔ 200 | ✖ 403 | ✖ 403 | ✔ 200 | ✖ 403 | ✖ 403 |
| POST /api/v1/admin/payouts/batch-run (`payout.batch_run`) | ✔ 200 | ✔ 200 | ✖ 403 | ✖ 403 | ✔ 200 | ✖ 403 | ✖ 403 |
| POST /api/v1/admin/payouts/{uuid}/mark-paid (`payout.mark_paid`) | ✔ 422 | ✖ 403 | ✖ 403 | ✖ 403 | ✔ 422 | ✖ 403 | ✖ 403 |
| GET /api/v1/admin/risk-fund (`risk.read`) | ✔ 200 | ✔ 200 | ✖ 403 | ✖ 403 | ✖ 403 | ✔ 200 | ✖ 403 |
| POST /api/v1/admin/risk-fund/allocate (`risk.write`) | ✔ 422 | ✔ 422 | ✖ 403 | ✖ 403 | ✖ 403 | ✔ 422 | ✖ 403 |
| GET /api/v1/admin/risk-claims (`risk.read`) | ✔ 200 | ✔ 200 | ✖ 403 | ✖ 403 | ✖ 403 | ✔ 200 | ✖ 403 |
| PATCH /api/v1/admin/risk-claims/{uuid} (`risk.write`) | ✔ 422 | ✔ 422 | ✖ 403 | ✖ 403 | ✖ 403 | ✔ 422 | ✖ 403 |
| GET /api/v1/admin/benefits (`benefit.read`) | ✔ 200 | ✔ 200 | ✖ 403 | ✖ 403 | ✖ 403 | ✖ 403 | ✔ 200 |
| POST /api/v1/admin/benefits (`benefit.write`) | ✔ 422 | ✖ 403 | ✖ 403 | ✖ 403 | ✖ 403 | ✖ 403 | ✔ 422 |
| GET /api/v1/admin/benefit-claims (`benefit.read`) | ✔ 200 | ✔ 200 | ✖ 403 | ✖ 403 | ✖ 403 | ✖ 403 | ✔ 200 |
| PATCH /api/v1/admin/benefit-claims/{uuid} (`benefit.write`) | ✔ 422 | ✖ 403 | ✖ 403 | ✖ 403 | ✖ 403 | ✖ 403 | ✔ 422 |
| GET /api/v1/admin/security-incidents (`security.read`) | ✔ 200 | ✔ 200 | ✖ 403 | ✖ 403 | ✖ 403 | ✖ 403 | ✖ 403 |
| POST /api/v1/admin/security-incidents (`security.write`) | ✔ 422 | ✔ 422 | ✖ 403 | ✖ 403 | ✖ 403 | ✖ 403 | ✖ 403 |
| PATCH /api/v1/admin/security-incidents/{uuid} (`security.write`) | ✔ 422 | ✔ 422 | ✖ 403 | ✖ 403 | ✖ 403 | ✖ 403 | ✖ 403 |
| GET /api/v1/admin/staff-users (`staff.read`) | ✔ 200 | ✖ 403 | ✖ 403 | ✖ 403 | ✖ 403 | ✖ 403 | ✖ 403 |
| POST /api/v1/admin/staff-users (`staff.write`) | ✔ 422 | ✖ 403 | ✖ 403 | ✖ 403 | ✖ 403 | ✖ 403 | ✖ 403 |
| GET /api/v1/admin/staff-users/{uuid} (`staff.read`) | ✔ 404 | ✖ 403 | ✖ 403 | ✖ 403 | ✖ 403 | ✖ 403 | ✖ 403 |
| PATCH /api/v1/admin/staff-users/{uuid} (`staff.write`) | ✔ 422 | ✖ 403 | ✖ 403 | ✖ 403 | ✖ 403 | ✖ 403 | ✖ 403 |
| POST /api/v1/admin/staff-users/{uuid}/reset-password (`staff.write`) | ✔ 404 | ✖ 403 | ✖ 403 | ✖ 403 | ✖ 403 | ✖ 403 | ✖ 403 |
| GET /api/v1/admin/roles (`role.read`) | ✔ 200 | ✔ 200 | ✖ 403 | ✖ 403 | ✖ 403 | ✖ 403 | ✖ 403 |
| GET /api/v1/admin/audit-logs (`audit.read`) | ✔ 200 | ✔ 200 | ✖ 403 | ✖ 403 | ✖ 403 | ✖ 403 | ✖ 403 |
| GET /api/v1/admin/settings (`settings.read`) | ✔ 200 | ✖ 403 | ✖ 403 | ✖ 403 | ✖ 403 | ✖ 403 | ✖ 403 |
| PATCH /api/v1/admin/settings/{key} (`settings.write`) | ✔ 422 | ✖ 403 | ✖ 403 | ✖ 403 | ✖ 403 | ✖ 403 | ✖ 403 |
| GET /api/v1/health/queue (`system.health_queue`) | ✔ 200 | ✖ 403 | ✖ 403 | ✖ 403 | ✖ 403 | ✖ 403 | ✖ 403 |
| GET /api/v1/admin/reports/contributions (`report.finance`) | ✔ 200 | ✔ 200 | ✖ 403 | ✖ 403 | ✔ 200 | ✖ 403 | ✖ 403 |
| GET /api/v1/admin/reports/payouts (`report.finance`) | ✔ 200 | ✔ 200 | ✖ 403 | ✖ 403 | ✔ 200 | ✖ 403 | ✖ 403 |
| GET /api/v1/admin/reports/reinsertions (`report.finance`) | ✔ 200 | ✔ 200 | ✖ 403 | ✖ 403 | ✔ 200 | ✖ 403 | ✖ 403 |
| GET /api/v1/admin/reports/referrals (`report.finance`) | ✔ 200 | ✔ 200 | ✖ 403 | ✖ 403 | ✔ 200 | ✖ 403 | ✖ 403 |
| GET /api/v1/admin/reports/risk (`report.risk`) | ✔ 200 | ✔ 200 | ✖ 403 | ✖ 403 | ✖ 403 | ✔ 200 | ✖ 403 |
| GET /api/v1/admin/reports/security (`report.security`) | ✔ 200 | ✔ 200 | ✖ 403 | ✖ 403 | ✖ 403 | ✖ 403 | ✖ 403 |
