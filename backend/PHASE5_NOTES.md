# Phase 5 — RBAC + OpenAPI freeze: notes

Scope: the full admin API surface, role/permission enforcement on every admin route, one OpenAPI 3.1 file
with Swagger UI, and the `api-v1.0` freeze. No UI (Phase 6 builds the admin console on this contract).

## 1. What was built

| Deliverable | Where |
|---|---|
| 1. Roles enforced (7 roles) | `src/Application/Admin/Permissions.php` (permission → roles), `RequirePermissionMiddleware` on every admin route; `RoleMatrixTest` |
| 2. Identities list/detail + PATCH kyc + notifications (+ PATCH status) | `AdminIdentityService`; templates `kyc.verified`, `kyc.rejected`; `AdminIdentityApiTest` |
| 3. `GET /api/v1/admin/dashboard` | `AdminNetworkService::dashboard` |
| 4. Matrices list/detail; force-advance with mandatory reason + audit | `AdminNetworkService`; `ProgressionService::forceAdvance`; `AdminNetworkApiTest` |
| 5. Risk fund + claims; benefits + benefit claims; security incidents | `RiskService`, `BenefitService`, `SecurityIncidentService`; templates `benefit.claim_update`, `security.alert`; `AdminOperationsApiTest` |
| 6. Staff users + role assignment (Super Admin) | `StaffService`; `AdminSystemApiTest` |
| 7. `GET /api/v1/admin/audit-logs` (filters, CSV export) | `AuditLogService` |
| 8. `GET /api/v1/health` (+ `/health/queue`) | `SystemController`, `AdminSystemController::queueHealth` |
| 9. IDOR | `IdorTest` (another member's BC answers exactly like a missing one: 404) |
| 10. Member cannot mark-paid / KYC-admin | `RoleMatrixTest` (member token → 401 on all 38 admin routes, plus real targets) |
| 11. Single `openapi.yaml` + Swagger UI at `/api/docs` (dev) | `openapi/openapi.yaml` (48 paths, 52 operations); `OpenApiContractTest` |
| 12. Tag `api-v1.0` | see §9 |
| Staff auth completed (refresh 30 d rotated, logout, change password, me) | `AdminAuthService`; migration `0031_admin_rbac_support.sql` |
| Also from the PRD admin catalogue | `GET /admin/board-contributions` (+ detail), `GET /admin/payouts`, `GET /admin/reports/{type}`, `GET/PATCH /admin/settings` |

Every state-changing admin action writes `audit_log` with `ActorType = ADMIN`, the admin's id, IP and user agent.

## 2. Authentication for staff

* Login `{Email, Password}` → access token 15 min (audience `digital-adashe-admin`) + refresh token 30 days.
* Refresh is single use: each refresh returns a new pair; presenting a used token revokes the whole session
  (same rule as members). Tokens are stored only as SHA-256 hashes (`admin_refresh_token`).
* The role, `IsActive` and `MustChangePassword` are read from `admin_user` on **every** request, so a role change,
  deactivation, password reset or revoked session takes effect immediately ("or immediate revoke" — Admin Web §2.2).
* `MustChangePassword` (invited staff, or after a reset): only `/admin/auth/me`, `/admin/auth/password` and
  `/admin/auth/logout` work; everything else answers `403 PASSWORD_CHANGE_REQUIRED`.
* Member tokens never work on admin routes (401) and admin tokens never work on member routes (401).

## 3. Role → permission matrix and how PRD conflicts were resolved

The PRDs disagree in a few places. Order of precedence used: (1) a sentence on the endpoint itself in the
Detailed Endpoints PRD, (2) its §10 matrix, (3) the Admin Web PRD §2.1 role list (the only source for
RISK_MANAGER and MEMBER_WELFARE, which §10 omits).

| Permission | SUPER_ADMIN | CEO | NETWORK_ADMIN | IDENTITY_OFFICER | TREASURER | RISK_MANAGER | MEMBER_WELFARE | Source |
|---|---|---|---|---|---|---|---|---|
| dashboard.read | ✔ | ✔ | ✔ | | ✔ | | | §10 |
| identity.read / kyc.approve / status.write | ✔ | ✔ | | ✔ | | | | §5 header, §10 |
| network.read (BCs, matrices) | ✔ | ✔ | ✔ | | | | | §10 |
| network.force_advance | ✔ | | ✔ | | | | | §6 "Only SUPER_ADMIN or NETWORK_ADMIN" (§10 also ticks CEO) |
| payout.read / batch_run | ✔ | ✔ | | | ✔ | | | §7 "Only TREASURER / SUPER_ADMIN / CEO" |
| payout.mark_paid | ✔ | | | | ✔ | | | AI-Native REQ-PAY-003 + Admin Web §2.1 (§10 also ticks CEO) — **decision for review** |
| report.finance | ✔ | ✔ | | | ✔ | | | Admin Web §2.1 |
| risk.read / risk.write / report.risk | ✔ | ✔ | | | | ✔ | | §10 + Admin Web §2.1 |
| benefit.read | ✔ | ✔ | | | | | ✔ | Admin Web §2.1 (CEO oversight) |
| benefit.write | ✔ | | | | | | ✔ | Admin Web §2.1 |
| security.read / write / report.security | ✔ | ✔ | | | | | | Admin Web §9 |
| staff.read / staff.write | ✔ | | | | | | | Admin Web §10 |
| role.read | ✔ | ✔ | | | | | | Admin Web §10.2 "Read-only view for CEO" |
| audit.read | ✔ | ✔ | | | | | | Admin Web §11 |
| settings.read / write, system.health_queue | ✔ | | | | | | | §9, §10 |

* The seven roles are fixed by the schema (`admin_user.Role` CHECK). "Super Admin can create custom roles"
  (Admin Web §2.2) would need a role/permission table — **not built**; `GET /admin/roles` shows the matrix read-only.
* CEO vs mark-paid and CEO vs force-advance: the endpoint sentences / REQ-PAY-003 were followed (segregation of
  duties). If the reviewer prefers the §10 ticks, it is a one-line change in `Permissions::MAP` plus `RoleMatrixTest`.

## 4. State rules chosen where the PRD names states but no transitions

| Resource | Allowed transitions |
|---|---|
| KYC | PENDING → VERIFIED \| REJECTED; REJECTED → VERIFIED. VERIFIED is not revoked here (suspend the account instead). Reason required for REJECTED. |
| Account status | ACTIVE ⇄ SUSPENDED; ACTIVE \| SUSPENDED → CLOSED (final). Reason required. Suspend/close revokes all member sessions. |
| Risk claim | SUBMITTED → UNDER_REVIEW → APPROVED \| REJECTED; APPROVED → PAID (Admin Web §8). APPROVED needs AmountApproved ≤ AmountRequested; REJECTED needs Notes; PAID writes a risk-fund OUTFLOW and the fund can never go below zero. |
| Benefit claim | SUBMITTED → APPROVED \| REJECTED; APPROVED → FULFILLED \| REJECTED. FULFILLED takes the quantity out of stock (422 if not enough). REJECTED needs Notes. |
| Security incident | OPEN → INVESTIGATING \| RESOLVED \| CLOSED; INVESTIGATING → RESOLVED \| CLOSED; RESOLVED → INVESTIGATING \| CLOSED; CLOSED final. |
| Staff user | The last active SUPER_ADMIN can never be deactivated or given another role (Admin Web §10.1). |

## 5. Money stays exactly as the PRD

* Force-advance goes through `sp_AdvanceBoardLevel`, so a manual advance pays exactly the PRD amount for that level
  (L2 = 1250 only if HasReferred = 1, L3 = 7500 …) and reaching L9 runs reinsertion (net 370000). It can only move
  one level at a time; the reason (≥ 10 characters) and full before/after values are in `audit_log` (`FORCE_ADVANCED`).
* `PATCH /admin/settings/{key}`: the money keys (`CONTRIBUTION_AMOUNT`, `REINSERTION_FEE`, `REFERRAL_BONUS_L2`,
  `PAYOUT_L3` … `PAYOUT_L9_GROSS`) are **locked (422)**. The engine pays from `fn_GetPayoutAmount`, not from
  `system_setting`, so editing the row would show an amount the system does not pay, against the non-negotiable
  "amounts EXACTLY as PRDs". Other settings (e.g. `WEEKLY_PAYOUT_DAY`, `RISK_FUND_TARGET_PCT`) are editable and audited.

## 6. Known gaps (documented, not invented)

* **Matrices:** `board_matrix` rows are written by board splits (REQ-BP-003/004), which no phase has built yet.
  The endpoints work (tested with a fixture row) but return an empty list on real data until splits exist.
* **Risk and benefit claims are never created through the API:** the PRD has no member endpoint to submit them
  (the member web/mobile PRDs will need one). Tests insert claims as fixtures.
* **security.alert** goes to `SECURITY_ALERT_EMAILS` (staff). `notification.PersonalIdentityId` is NOT NULL, so
  staff sends have no notification row; the send is audited (`SECURITY_ALERT_QUEUED`) instead.
* **referral.bonus_paid** template (API-First §2.6) is still not sent: marking an L2 bonus paid sends
  `payout.credited` (REQ-API-PAY-01). Open question Q18.
* **Contribution confirmation by a Treasurer** (Admin Web §7.2) needs a pending-payment flow that Phase 3 does not
  have (payments are confirmed at creation — Q15).
* **Member read endpoints** in the PRD catalogue that no phase has delivered yet — `GET /me/wallet`,
  `/me/wallet/transactions`, `/me/payouts`, `/me/notifications` (+ read), `PATCH /me`, `/board-contributions/{uuid}/tree`,
  `/history`, `/referrals` — are **not** in `api-v1.0`. Adding them later is an additive change and allowed by the freeze,
  but the member web (Phase 7) needs them: they should be added before Phase 7 starts.
* Impersonation (Admin Web §5.1, "Super Admin only") — not built.

## 7. Health

`GET /api/v1/health` is public and returns the PRD body as-is (not wrapped in `data`): database is checked with
`SELECT 1` (503 + `degraded` when it fails); `redis` is `not_configured` (there is no Redis — the queue runs in-process,
deferred until after the response); `version` is `1.0.0`. `GET /api/v1/health/queue` (SUPER_ADMIN) reports the
notification table as the persisted queue: pending, failed, sent, oldest pending.

## 8. OpenAPI + Swagger UI

* `openapi/openapi.yaml` is the single contract (the Phase 2–4 fragments were merged into it and removed).
* `OpenApiContractTest` checks, both ways, that every routed `/api/v1` operation is documented and every documented
  operation is routed (52), that every admin operation uses `AdminBearerAuth` and names its permission, and that the
  docs are served.
* Swagger UI: `composer serve`, then **http://localhost:8080/api/docs** (or your Laragon host + `/api/docs`).
  Assets come from jsDelivr, pinned to swagger-ui-dist 5.17.14 with Subresource Integrity; the page has its own
  strict CSP and no inline script. Enabled when `APP_ENV` is `local`/`testing`; set `DOCS_ENABLED=true|false` to override.
  Disabled → 404.

## 9. Freeze and the `api-v1.0` tag

From `api-v1.0` on, `openapi.yaml` changes are **additive only**: new paths, new optional request fields, new
response fields, new enum values that clients can ignore. Never rename/remove/retype a path, field, status code or
permission. To tag (after the gate review and a green local run):

```bash
git add -A && git commit -m "Phase 5: admin API, RBAC, OpenAPI 3.1 freeze"
git tag -a api-v1.0 -m "Digital Adashe API v1.0 — OpenAPI frozen (additive changes only)"
git push origin api-v1.0        # if you use a remote
```

## 10. Upgrading an existing database

```bash
php bin/db.php migrate     # 0031: admin_user.MustChangePassword, admin_refresh_token, risk_claim.Notes, 2 indexes
```

Existing staff logins keep working; they receive a refresh token from their next login on.

## 11. Open questions

| # | Question |
|---|---|
| Q18 (new) | Should an L2 referral bonus send `referral.bonus_paid` instead of (or as well as) `payout.credited`? |
| Q19 (new) | CEO on mark-paid and force-advance: §10 ticks CEO, the endpoint text / REQ-PAY-003 do not. Kept them out. |
| Q20 (new) | Custom roles (Admin Web §2.2) need a schema change (roles + permissions tables). Wanted for v1? |
| Q21 (new) | How do members submit risk claims and benefit claims (no endpoint in any PRD)? |
| Q2, Q13, Q15–Q17 | Carried from earlier phases (see PHASE4_NOTES). |
