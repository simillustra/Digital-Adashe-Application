# SECURITY_REPORT — Digital Adashe MVP (Phase 9)

| | |
|---|---|
| Scope | Backend API (`backend/`, OpenAPI 1.1.0 — 67 operations), admin web, member web, mobile app (Phase 8), database schema (33 migrations), production configuration |
| Date | 2026-12-03 |
| Method | Automated security suites run against the real stack and MySQL 8 (Phase 5 + Phase 9: 38 Phase 9 tests, ~3,000 assertions), black-box HTTP journey, production-mode HTTP smoke, manual code review, dependency audits |
| Result | **PASS — no open Critical or High findings.** 6 findings fixed in this phase; 2 Low and 3 Info items accepted with mitigations (§2) |

Severity: **Critical** — direct loss of money or of all accounts; **High** — a realistic attack on many users or on
money controls; **Medium** — needs extra conditions; **Low** — defence in depth; **Info** — no direct risk.

## 1. Results by control

| Control (PRD) | Verified by | Result |
|---|---|---|
| Authentication: JWT access 15 min, refresh 30 days, rotated on use, reuse revokes the session | `AuthApiTest` (Phase 2), `AdminSystemApiTest`, `ProductionConfigTest` (rotation) | PASS |
| Forged / confused tokens refused: alg=none, wrong key, wrong audience, expired, swapped subject, refresh-as-access, admin↔member | `IdorExpandedTest::testTokenConfusionAndForgedTokensAre401` | PASS (all 401) |
| Object-level authorisation (IDOR): every BC-scoped member route with another member's BC (own downline and unrelated) → 404 identical to a missing BC; lists own-only; notifications; mass assignment on PATCH /me; member token on all 38 admin routes → 401 | `IdorExpandedTest` (7 tests) + Phase 5 `IdorTest` | PASS |
| Network views show names, never phone / email / ID number / bank / wallet | `IdorExpandedTest::testNetworkViewsShowNamesNotPersonalData` | PASS |
| RBAC on every admin route | Phase 5 `RoleMatrixTest`: 34 permissioned routes × 7 roles; routes without a permission are session-only | PASS |
| Role matrix by effect: KYC (SA, CEO, IO), mark-paid (SA, TR), force-advance (SA, NA), settings (SA), staff role change (SA); no self-promotion | `RoleMatrixEffectsTest` — refused roles get 403, nothing changes, no audit row | PASS |
| Rate limits (REQ-SEC-03, 10/min) on all 7 auth endpoints, production MySQL limiter: 11th → 429 + Retry-After, per-IP, per-phone / per-email across IPs, window reset; password change per member | `AuthRateLimitTest` (10 tests) | PASS |
| Every state-changing action → `audit_log` (all 31 POST/PATCH routes, with actor and client IP); money, KYC, force-advance, role-change invariants; append-only | `AuditCoverageTest` | PASS |
| Money integrity: exact PRD amounts, L2 bonus only with HasReferred = 1, L9 375000 − 5000 = 370000 credited exactly once, L9 never marked paid again, money settings locked, DB-level uniqueness | `Phase4CriticalTest`, `EndToEndJourneyTest`, `SchemaReviewTest` | PASS |
| `/api/docs` not available in production | `ProductionConfigTest` + HTTP smoke (`evidence/phase9/production-smoke.txt`) | PASS (404 even with `DOCS_ENABLED=true`) |
| Transport & headers: HSTS (https production), CSP `default-src 'none'`, nosniff, DENY, no-referrer, no-store, no X-Powered-By | `ProductionConfigTest`, HTTP smoke | PASS |
| Errors never leak internals (generic 500, details only in the server log) | `ProductionConfigTest` | PASS |
| Secrets: none in the repository; unsafe `JWT_SECRET` refuses to boot in production; production config checker | secret scan (§3), `ProductionConfigTest`, `bin/check-production-config.php` | PASS |
| Passwords: Argon2id (64 MiB / 4), rehash on login; reset tokens single-use, 60 min, hashed | Phase 2 tests | PASS |

## 2. Findings

| ID | Severity | Finding | Status |
|---|---|---|---|
| F-01 | **High** | Behind a reverse proxy / load balancer the API saw only the proxy's IP: every client shared one auth rate-limit bucket (10 logins per minute for the whole population — an easy lockout of all members) and `audit_log.IpAddress` recorded the proxy. | **Fixed** — `ClientIpMiddleware` + `TRUSTED_PROXIES` (X-Forwarded-For read right-to-left only from listed proxies; spoofed entries ignored; default unchanged). Tests: `AuthRateLimitTest::testForwardedForIsIgnoredUnlessThePeerIsATrustedProxy`. Deploy: RUNBOOK §3.2. |
| F-02 | Medium | `DOCS_ENABLED=true` in production published Swagger UI and the full API contract (admin routes included). | **Fixed** — docs are served only when `APP_ENV` is `local`/`testing`. |
| F-03 | Medium | No database-level guarantee against a second payout for the same BC and level, or a second wallet credit of the same payout (the procedures prevented both with locks; a future bug or a manual fix could not be stopped by the database). | **Fixed** — migration `0033_money_uniqueness_guards.sql` (UNIQUE keys; pre-check documented). |
| F-04 | Medium | Mobile dev tooling: `@capacitor/assets@3` pulled an old `@capacitor/cli` with a **critical** `tar` path-traversal advisory (build machine only; not in the app). | **Fixed** — upgraded to `@capacitor/assets@4`; mobile build and unit tests re-run. |
| F-05 | Low | Repository hygiene: the root `.gitignore` excluded `mobile/android` and `mobile/ios` (the Phase 8 native projects are missing from commit `0d11c07`), and Android signing keystores were not ignored. | **Fixed** — native projects un-ignored (their own `.gitignore` keeps build output out); `*.jks`, `*.keystore`, `keystore.properties` ignored. **Action:** commit `mobile/android` and `mobile/ios`. |
| F-06 | Low | No HSTS header from the API. | **Fixed** — sent in production with an https `APP_URL`. |
| F-07 | Low | Remaining dev-tooling advisories in the Angular 20 CLI chain (`tar` high, `minimatch`/`glob`/`sigstore` moderate) in admin-web, member-web and mobile. Build-time only; `npm audit --omit=dev` = **0** in all three apps; the fixed versions need Angular CLI 22 (the PRDs mandate Angular 20). | **Accepted** — builds run from the lockfile on a trusted machine/CI (`npm ci`); re-check on each Angular 20 patch release. |
| F-08 | Low | Web apps keep the refresh token in `sessionStorage` (Phase 6/7 design); an XSS bug would expose it. | **Accepted with mitigation** — Angular escapes all bindings, no `innerHTML` with server data, and RUNBOOK §3.2 gives a strict CSP for the web apps (verified: 0 violations, `evidence/phase9/web-csp-check.txt`); refresh tokens rotate and reuse revokes the session. Mobile stores it in Keychain/Keystore. |
| F-09 | Info | The member tree shows downline referral codes. | **By design** — referral codes are meant to be shared; no personal data is exposed (tested). |
| F-10 | Info | `composer audit` could not reach packagist from the build sandbox. | Manual check of the 8 locked packages (§4): no advisory affects the locked versions. RUNBOOK §3.1 runs `composer audit` on every build. |
| F-11 | Info | Expired sessions / refresh tokens / reset tokens and notifications are not pruned (`audit_log` is append-only by design). | Recorded for general availability (PHASE9_NOTES §4, Q26); no security impact at pilot scale. |

No Critical or High finding is open.

## 3. Manual review notes

- **SQL injection:** every query with dynamic text was reviewed. Column names come from fixed lists (`LEFT`/`RIGHT`
  slots, the editable-profile whitelist, duplicate checks), `WHERE` clauses are assembled from fixed fragments with
  bound `?` parameters, and `LIMIT`/`OFFSET` are integers validated by `ListQuery` (1–100 per page). No user input
  reaches SQL text.
- **Email:** recipient addresses are validated and rejected if they contain CR/LF; subjects are MIME-encoded; every
  template value goes through `htmlspecialchars(ENT_QUOTES | ENT_SUBSTITUTE)`.
- **CSV export:** non-numeric cells that start with `=`, `+`, `-`, `@`, tab or CR are neutralised (Phase 5 test); the export itself is audited.
- **Secret scan:** the tree (excluding `node_modules`/`vendor`) has no private keys, cloud/API tokens, JWT secrets or
  passwords; `.env` is git-ignored; `.env.example` holds only a placeholder that refuses to boot in production.
- **Session model:** every request checks the server-side session (revocation is immediate); suspending a member or
  deactivating a staff user stops existing tokens at once; `bin/revoke-sessions.php` signs everyone out after a leak (tested).

## 4. Dependency audit (2026-12-03)

| Component | Shipped dependencies | Dev / build tooling |
|---|---|---|
| backend (Composer, 8 packages) | `lcobucci/jwt` 5.6.2 (only advisory, CVE-2021-41106, affects < 4.1.5), `nyholm/psr7` 1.8.3 (GHSA-wjfc-pgfp-pv9c fixed in 1.6.1), `nikic/fast-route` 1.3.1, `psr/*` interfaces — **no known advisory** | phpunit (dev only) |
| admin-web | `npm audit --omit=dev`: **0** | 1 high + 10 moderate (Angular CLI 20 chain — F-07) |
| member-web | **0** | 1 high + 10 moderate (F-07) |
| mobile | **0** | 1 high + 10 moderate (F-07); critical removed (F-04) |

## 5. Production readiness for the controlled pilot

Ready, provided the deployment follows `backend/RUNBOOK.md`: `php bin/check-production-config.php` shows 0 FAIL,
`TRUSTED_PROXIES` is set if a proxy fronts PHP, migrations 0001–0033 are applied with the owner account, the web apps
are served same-origin over HTTPS with the CSP in §3.2, and the mail transport is tested (§5).

Evidence: `evidence/phase9/` — `security-*.json`, `schema-review.json`, `phpunit-full.txt`, `phpunit-junit.xml`,
`production-smoke.txt`, `production-config-check.txt`, `web-csp-check.txt`.
