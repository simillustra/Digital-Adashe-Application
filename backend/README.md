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
composer serve         # = php -S localhost:8080 -t public  → API at http://localhost:8080/api/v1
```

`public/index.php` is the front controller (`Adashe\Http\Application`). In Laragon you can also point
a virtual host's document root at `backend/public`. Set a real `JWT_SECRET` in `.env` first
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

Contract: [`openapi/fragments/auth.yaml`](openapi/fragments/auth.yaml) (OpenAPI 3.1; merged into the
single `openapi.yaml` + Swagger UI in Phase 5). Design, security decisions, PRD conflicts and open
questions: [`PHASE2_NOTES.md`](PHASE2_NOTES.md).

```bash
curl -s -X POST http://localhost:8080/api/v1/auth/register -H "Content-Type: application/json" \
  -d '{"FullName":"Adaobi Okonkwo","Phone":"+2348012345678","Email":"adaobi@example.com","GovIdType":"NIN","GovIdNumber":"12345678901","Password":"SecurePass1!","PasswordConfirmation":"SecurePass1!"}'
```

Emails (`auth.welcome`, `auth.password_reset`) go through `NotificationService` → `PhpMailAdapter`
(PHP `mail()` + inline HTML from `resources/templates/email/`). Each send is recorded in `notification`
(`QUEUED` → `SENT`/`FAILED`). Without a configured mail transport (Laragon: *Menu → Preferences → Mail*),
`mail()` returns false and the row is `FAILED` — the API response is unaffected.

## Evidence scripts

```bash
composer evidence:phase0   # = php bin/phase0-evidence.php → ../evidence/phase0/*.txt, exit 0 = PASS
composer evidence:phase2   # = php bin/phase2-evidence.php (needs `composer serve` running) → ../evidence/phase2/
```

## Other commands

```bash
composer db:migrate    # php bin/db.php migrate — apply pending migrations
composer db:seed       # php bin/db.php seed    — system_setting (idempotent)
composer db:verify     # php bin/db.php verify  — Phase 1 gate checks, exit 1 on any FAIL
composer db:status     # php bin/db.php status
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
  phase0-evidence.php, phase2-evidence.php
openapi/fragments/  # per-phase OpenAPI fragments (merged in Phase 5)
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

Phase 2+ fragments live in `openapi/fragments/`. From Phase 5: merge into one `openapi.yaml`, serve Swagger UI at `/api/docs` in development only, freeze, tag `api-v1.0`.
