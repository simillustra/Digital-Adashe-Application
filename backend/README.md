# Digital Adashe — Backend

API-first PHP 8.2+ service. Build only through gated phases in `../AI_PROMPTS/` and `../PROGRESS.md`.

## Prerequisites

- PHP **8.2+** with `pdo_mysql`, `mbstring`, `json`, `sodium`, `openssl` and Argon2 support (Laragon: *Menu → PHP → Extensions*)
- Composer 2
- MySQL 8.0.16+ (from Phase 1)

## Install

```bash
cd backend
cp .env.example .env      # PowerShell: Copy-Item .env.example .env
# edit .env with local values — .env is git-ignored, never commit it
composer install
```

Commit the generated `composer.lock` (this is an application, so installs must be reproducible).
`config.platform.php` is pinned to 8.2.0, so the lock resolves for PHP 8.2 even if you run 8.4.

## Test

```bash
composer test:unit          # Unit suite — no database (smoke, JWT, Argon2id, validation, mail adapter, templates)
composer test:integration   # Integration — needs MySQL running + DB_TEST_* in .env
composer test               # everything
```

The integration suite **builds its own test database**: before the first DB test it creates
`DB_TEST_DATABASE` (must end in `_test`) if missing and runs `bin/db.php fresh --force` on it,
so the schema always matches `database/migrations`. `DB_TEST_USERNAME` needs CREATE + SUPER
(Laragon `root`). `DB_TEST_SKIP_PROVISION=1` uses the database as-is.

```
```

## Serve

```bash
composer serve         # = php -S localhost:8080 -t public bin/dev-router.php  → API at http://localhost:8080/api/v1
```

`public/index.php` is the front controller (`Adashe\Http\Application`). `bin/dev-router.php` sends every request
to it under the built-in server (without it, URLs ending in `.js`/`.yaml` such as `/api/docs/swagger-init.js` 404).
In Laragon you can also point a virtual host's document root at `backend/public`; `public/.htaccess` does the same
routing for Apache (needs `mod_rewrite`) and passes the `Authorization` header through. Set a real `JWT_SECRET` in `.env` first
(`php -r "echo base64_encode(random_bytes(48));"`) — the API refuses to boot with a short or placeholder secret
outside `APP_ENV=local|testing`.

## Auth API (Phase 2)

| Method | Path | Auth | Rate limit |
|---|---|---|---|
| POST | `/api/v1/auth/register` | — | 10/min per IP |
| POST | `/api/v1/auth/login` | — | 10/min per IP + per phone |
| POST | `/api/v1/auth/refresh` | — | 10/min per IP |
| POST | `/api/v1/auth/logout` | Bearer | 120/min per member |
| POST | `/api/v1/auth/password/forgot` | — | 10/min per IP + per phone |
| POST | `/api/v1/auth/password/reset` | — | 10/min per IP |
| GET  | `/api/v1/auth/me` | Bearer | 120/min per member |

Contract: [`openapi/openapi.yaml`](openapi/openapi.yaml) (OpenAPI 3.1, frozen at `api-v1.0`). Design, security decisions, PRD conflicts and open
questions: [`PHASE2_NOTES.md`](PHASE2_NOTES.md).

```bash
curl -s -X POST http://localhost:8080/api/v1/auth/register -H "Content-Type: application/json" \
  -d '{"FullName":"Adaobi Okonkwo","Phone":"+2348012345678","Email":"adaobi@example.com","GovIdType":"NIN","GovIdNumber":"12345678901","Password":"SecurePass1!","PasswordConfirmation":"SecurePass1!"}'
```

Emails (`auth.welcome`, `auth.password_reset`) go through `NotificationService` → `PhpMailAdapter`
(PHP `mail()` + inline HTML from `resources/templates/email/`). Each send is recorded in `notification`
(`QUEUED` → `SENT`/`FAILED`). Without a configured mail transport (Laragon: *Menu → Preferences → Mail*),
`mail()` returns false and the row is `FAILED` — the API response is unaffected.

## Board Contributions API (Phase 3)

| Method | Path | Notes |
|---|---|---|
| POST | `/api/v1/board-contributions` | Bearer + `Idempotency-Key: <uuid>` (required). KYC must be VERIFIED (else 403). |
| GET  | `/api/v1/board-contributions/{uuid}` | Own BCs only (others → 404) |
| GET  | `/api/v1/board-contributions/{uuid}/status` | `ContributionStatus` + `ReinsertionStatus` |
| GET  | `/api/v1/me/board-contributions` | `?status=&page=&per_page=` (max 100) |

```bash
curl -s -X POST http://localhost:8080/api/v1/board-contributions \
  -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" \
  -H "Idempotency-Key: $(php -r 'echo bin2hex(random_bytes(4));')-0000-4000-8000-000000000001" \
  -d '{"PaymentMethod":"BANK_TRANSFER","PaymentReference":"TRX-998877","ReferralCode":"A1B2C3D4E5"}'
```

Always 5000.00. Optional `ReferralCode` → referrer `HasReferred=1` + `referral_event`, and the new BC is
placed under the referrer (or spilled breadth-first in the referrer's tree). Retrying with the same
`Idempotency-Key` returns the original 201 (`Idempotent-Replayed: true`) and creates nothing.
Placement algorithm, decisions and open questions: [`PHASE3_NOTES.md`](PHASE3_NOTES.md).
Contract: [`openapi/openapi.yaml`](openapi/openapi.yaml).

The tree is guarded by the database as well: migration `0039_binary_tree_guards.sql` (at most 2 children per BC,
one parent per BC). Run `php bin/db.php migrate` with the migration account, after the pre-check queries in its
header. Concurrency: `tests/Integration/Http/PlacementConcurrencyTest.php` races real parallel joins
(PHASE3_NOTES §9).

> Verify a member's KYC with `PATCH /api/v1/admin/personal-identities/{uuid}/kyc` (IDENTITY_OFFICER, CEO or SUPER_ADMIN) — see Phase 5 below.

## Contribution pay-in (Phase 3B — Paystack / Flutterwave)

Since Phase 3B a Board Contribution is created **only after the payment provider confirms the payment**
(`PAYMENT_GATE=PAYMENT_INTENT`, the default). The member never self-declares a payment any more.

| Method | Path | Notes |
|---|---|---|
| POST | `/api/v1/payments/contribution/quote` | `BaseAmount` 5000 + configured fees → `TotalAmount`, `FeeBreakdown` |
| POST | `/api/v1/payments/contribution/initiate` | `{ Provider, Method?, IdempotencyKey, ReferralCode? }` → `CheckoutUrl` (hosted checkout). 10/min per member |
| GET  | `/api/v1/payments/intents/{uuid}` | Own intents only |
| POST | `/api/v1/payments/intents/{uuid}/verify` | Asks the provider, then settles (client-side poll after checkout) |
| POST | `/api/v1/webhooks/payin/{provider}` | **Public**, signature-checked (`paystack`, `flutterwave`) |

Flow: quote → initiate → member pays at the provider → signed webhook (or verify) → intent `SUCCESS` →
`contribution_payment` CONFIRMED → BC created and placed (referral / spillover / auto-assign as in Phase 3) →
ledger rows → `payment.received` + `bc.created` emails. Duplicate webhooks change nothing.

**Configure (env only, never git):** `PAYSTACK_SECRET_KEY`, `FLUTTERWAVE_SECRET_KEY` + `FLUTTERWAVE_SECRET_HASH`
(use **sandbox** keys on dev machines), `PAYIN_CALLBACK_URL`. Point each provider dashboard's webhook at
`https://<api>/api/v1/webhooks/payin/paystack` / `…/flutterwave`. Fees and the intent TTL are admin settings
(`PATCH /api/v1/admin/settings/{key}`: `CONTRIBUTION_PROCESSING_FEE_FIXED`, `CONTRIBUTION_PROCESSING_FEE_PERCENT`,
`CONTRIBUTION_FEE_ABSORBED`, `PAYMENT_INTENT_TTL_MINUTES`). Run `composer payments:expire` from cron every few minutes.

**Local without keys:** `APP_ENV=local PAYIN_HTTP_SIMULATOR=1` fakes both providers (refused outside local/testing).
The old self-declared CASH path (`PAYMENT_GATE=DECLARED`) is kept only for local/test runs — the member web of
Phase 7 still uses it until the pay-contribution screen is built (UI follow-on).

Design, decisions and open questions: [`PHASE3B_NOTES.md`](PHASE3B_NOTES.md).

## Progression, payouts & reinsertion (Phase 4)

After every Board Contribution placed **with a referral code**, a `BoardProgressionJob` runs the
progression engine (`ProgressionService`) on all ancestors. A BC advances while
`TotalPartnersUnder + 1 >= fn_GetMinPartnersForLevel(next)` (1, 4, 8 … 512), through `sp_AdvanceBoardLevel`
(payout row `CALCULATED`; L2 = 1250 **only if** `HasReferred = 1`). At L9 `sp_ProcessReinsertion` credits
**370000** (375000 − 5000) to the wallet, marks the old BC `REINSERTED` and creates a new L1 / Bronze-3 BC.

| Method | Path | Roles |
|---|---|---|
| POST | `/api/v1/admin/auth/login` | any active staff account (`{Email, Password}` → 15-min admin token) |
| POST | `/api/v1/admin/payouts/batch-run` | TREASURER, SUPER_ADMIN, CEO — `CALCULATED → READY` (never L9) |
| POST | `/api/v1/admin/payouts/{uuid}/mark-paid` | TREASURER, SUPER_ADMIN — `READY → PAID`, wallet credit (`{PaymentReference}`) |

```bash
composer admin:create -- --email=treasurer@example.org --name="Ada Treasurer" --role=TREASURER   # password prompted (or ADMIN_PASSWORD env)
composer progression:sweep   # recovery: re-evaluate every BC that is due (idempotent)
composer test:phase4         # T1–T5 only → writes tests/REPORT.md
```

Decisions, the partner-count derivation and open questions: [`PHASE4_NOTES.md`](PHASE4_NOTES.md).
Contract: [`openapi/openapi.yaml`](openapi/openapi.yaml).

## Admin API, RBAC & Swagger (Phase 5)

Every admin route needs an admin token **and** one permission; roles are bundles of permissions
(`GET /api/v1/admin/roles`, or the table in [`PHASE5_NOTES.md`](PHASE5_NOTES.md) §3).

| Area | Routes (`/api/v1/admin/…`) |
|---|---|
| Staff auth | `auth/login`, `auth/refresh` (rotating, 30 d), `auth/logout`, `auth/password`, `auth/me` |
| Identity & KYC | `personal-identities` (list, `{uuid}`), `{uuid}/kyc` (VERIFIED/REJECTED → email), `{uuid}/status` |
| Network | `dashboard`, `board-contributions` (list, `{uuid}`), `board-contributions/{uuid}/force-advance` (reason required), `matrices` (list, `{uuid}`) |
| Finance | `payouts` (list), `payouts/batch-run`, `payouts/{uuid}/mark-paid`, `reports/{type}` (json/csv) |
| Risk, benefits, security | `risk-fund`, `risk-fund/allocate`, `risk-claims` (+ PATCH), `benefits` (+ POST), `benefit-claims` (+ PATCH), `security-incidents` (+ POST, PATCH) |
| Teams | `staff-users` (list, invite, `{uuid}`, PATCH role/active, `{uuid}/reset-password`), `roles` |
| System | `audit-logs` (filters, CSV export), `settings` (+ PATCH; money keys locked), `/api/v1/health` (public), `/api/v1/health/queue` |

First Super Admin (then invite everyone else through the API):

```bash
php bin/db.php migrate                                   # applies up to 0032
composer admin:create -- --email=you@example.org --name="Your Name" --role=SUPER_ADMIN
composer test:phase5                                     # role matrix, IDOR, OpenAPI contract, admin endpoints
```

## Member API (Phase 7 — additive to `api-v1.0`)

Endpoints the member web needs, added **additively** (no `api-v1.0` operation was renamed, removed or retyped —
`tests/Integration/Http/OpenApiContractTest.php` fails if one disappears; list in `openapi/api-v1.0.operations.txt`).
Contract version `1.1.0`. Details and decisions: [`PHASE7_NOTES.md`](PHASE7_NOTES.md).

| Group | Endpoints (`/api/v1/…`, member token) |
|---|---|
| Profile | `me` (GET, PATCH — email, next of kin, bank details; audited), `me/password` (current + new; other sessions end; audited) |
| Wallet & payouts | `me/wallet`, `me/wallet/transactions`, `me/payouts` |
| Notifications | `me/notifications` (`meta.unread`), `me/notifications/{id}/read`, `me/notifications/read-all` (audited) |
| Board Contribution | `board-contributions/{uuid}/tree?depth=1..4` (`IsYou` per seat), `/history`, `/referrals` (`meta.referral_bonus`) |
| Benefits | `me/benefits`, `me/benefit-claims` (GET, POST — KYC VERIFIED; audited) |

```bash
php bin/db.php migrate        # 0032: auth_session.RevokedReason += PASSWORD_CHANGED
composer test                 # includes tests/Integration/Http/MemberApiTest.php
```

## Hardening, E2E and security (Phase 9)

No new operations; hardening only. Details: [`PHASE9_NOTES.md`](PHASE9_NOTES.md). Operations: [`RUNBOOK.md`](RUNBOOK.md)
(migrate, deploy, rotate the JWT secret, mail). Reports: [`../E2E_REPORT.md`](../E2E_REPORT.md),
[`../SECURITY_REPORT.md`](../SECURITY_REPORT.md).

```bash
php bin/db.php migrate             # 0033: money uniqueness guards (pre-check in the file header / RUNBOOK §2)
composer test:phase9               # E2E journeys, IDOR, auth rate limits, role matrix, audit coverage, production config, schema review
PHASE9_EVIDENCE_DIR=../evidence/phase9 vendor/bin/phpunit --log-junit ../evidence/phase9/phpunit-junit.xml   # + JSON evidence
composer check:production          # php bin/check-production-config.php — before every deploy; exit 1 on any FAIL
composer report:phase9             # rebuild ../E2E_REPORT.md from ../evidence/phase9

# black-box journey over HTTP (writes data: throwaway / rehearsal database only)
E2E_BASE_URL=http://localhost:8080 E2E_SUPER_EMAIL=… E2E_SUPER_PASSWORD=… E2E_ALLOW_WRITES=1 composer e2e:journey -- --json=../evidence/phase9/e2e-blackbox.json

php bin/revoke-sessions.php --scope=all --reason="…" --yes   # sign everyone out (RUNBOOK §4)
```

New settings: `TRUSTED_PROXIES` (reverse proxy addresses — see `.env.example`). `/api/docs` is now **never** served
unless `APP_ENV` is `local`/`testing`, whatever `DOCS_ENABLED` says.

## Evidence scripts

```bash
composer evidence:phase0   # = php bin/phase0-evidence.php → ../evidence/phase0/*.txt, exit 0 = PASS
composer evidence:phase2   # = php bin/phase2-evidence.php (needs `composer serve` running) → ../evidence/phase2/
composer evidence:phase3   # = php bin/phase3-evidence.php (needs `composer serve` running) → ../evidence/phase3/
composer evidence:phase3b  # = php bin/phase3b-evidence.php (needs a simulator server; see the script header) → ../evidence/phase3b/
composer evidence:phase4   # = php bin/phase4-evidence.php → runs T1–T5, copies tests/REPORT.md + log to ../evidence/phase4/
composer evidence:phase5   # = php bin/phase5-evidence.php → role matrix, IDOR, OpenAPI contract → ../evidence/phase5/
```

## Other commands

```bash
composer db:migrate    # php bin/db.php migrate — apply pending migrations
composer db:seed       # php bin/db.php seed    — system_setting (idempotent)
composer db:verify     # php bin/db.php verify  — Phase 1 gate checks, exit 1 on any FAIL
composer db:status     # php bin/db.php status
composer payments:expire  # Phase 3B: PENDING pay-in intents past ExpiresAt → EXPIRED (cron)
```

## Database (Phase 1)

MySQL 8.0.16+. Full instructions (Laragon, privileges, test DB, PowerShell):
**[`database/README.md`](database/README.md)**. Design notes, PRD deviations and open
questions: [`database/PHASE1_NOTES.md`](database/PHASE1_NOTES.md). Evidence:
[`database/evidence/phase1/`](database/evidence/phase1/).

Quick start (Laragon, `root` / empty password):

```bash
mysql -u root -e "CREATE DATABASE digital_adashe CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
cp .env.example .env            # set DB_USERNAME=root, DB_PASSWORD=
php bin/db.php migrate
php bin/db.php seed
php bin/db.php verify           # expect: 35 checks, 35 passed => PHASE 1 VERIFY: PASS
```

## Structure

```
bin/
  db.php            # migrate / seed / verify / status / fresh
  phase0…phase5-evidence.php, admin-create.php, progression.php
openapi/openapi.yaml  # THE API contract (OpenAPI 3.1) — frozen at api-v1.0, additive changes only
public/
  index.php         # front controller
resources/templates/email/   # inline-HTML email templates (auth.welcome, auth.password_reset)
database/
  migrations/       # 0001–0021 (.sql, mysql-client compatible)
  seeds/
  verify/
src/
  Domain/           # entities, value objects, domain services (from Phase 3)
  Application/      # use cases — Auth/AuthService, AuthValidator
  Infrastructure/   # Config, PDO repositories, JWT, Argon2id, rate limiter, queue, clock
  Http/             # Application (composition root), Router, middleware, controllers
  Notifications/    # NotificationAdapterInterface, NotificationService, PhpMailAdapter, Notifier
tests/
  bootstrap.php     # autoload + .env
  Support/          # ApiTestCase (in-process HTTP + test DB + frozen clock + mail capture)
  Unit/             # FoundationSmokeTest, Security/, Auth/, Notifications/, Infrastructure/
  Integration/
    Database/       # Phase 1 routine/constraint tests
    Http/           # Phase 2 AuthApiTest
```

## OpenAPI

One file: [`openapi/openapi.yaml`](openapi/openapi.yaml) — every `/api/v1` route (52 operations), checked both ways by
`tests/Integration/Http/OpenApiContractTest.php`. **Frozen at git tag `api-v1.0`: additive changes only** (new paths,
new optional fields; never rename, remove or retype). See [`PHASE5_NOTES.md`](PHASE5_NOTES.md) §9.

**Swagger UI (development only):** `composer serve`, then open <http://localhost:8080/api/docs>
(on a Laragon virtual host: `http://<your-host>/api/docs`). Raw contract: `/api/docs/openapi.yaml`.
Enabled when `APP_ENV` is `local` or `testing` (`DOCS_ENABLED=false` turns it off there). Any other `APP_ENV` answers 404, even with `DOCS_ENABLED=true` (Phase 9).
