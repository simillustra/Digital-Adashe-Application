# Digital Adashe — Operations runbook (Phase 9)

For the people who run the pilot. Every command is run from `backend/` unless stated otherwise.
Secrets live only in the server's environment / `backend/.env` (never in the repository, never in chat or tickets).

| § | Procedure | When |
|---|---|---|
| 1 | [Accounts and environments](#1-accounts-and-environments) | once |
| 2 | [Migrate](#2-migrate) | every release with a new `database/migrations/*.sql` |
| 3 | [Deploy](#3-deploy) | every release |
| 4 | [Rotate the JWT secret](#4-rotate-the-jwt-secret) | every 90 days, when a person with access leaves, or after a suspected leak |
| 5 | [Mail configuration](#5-mail-configuration) | once, and whenever the mail provider changes |
| 6 | [Routine operations and incidents](#6-routine-operations-and-incidents) | as needed |

---

## 1. Accounts and environments

| Thing | Production rule |
|---|---|
| `APP_ENV` | `production` — anything other than `local` / `testing` is treated as production: Swagger UI and the raw OpenAPI file are **never** served, HSTS is sent (with an https `APP_URL`), and placeholder secrets refuse to boot. |
| Runtime DB account (`DB_USERNAME`) | e.g. `adashe_app`: `SELECT, INSERT, UPDATE, DELETE, EXECUTE` on the production schema only. **No** `SUPER`, `CREATE`, `DROP`, `ALTER`, `TRIGGER`. Never `root`. |
| Migration DB account | e.g. `adashe_owner`: owns the schema, has `CREATE, ALTER, DROP, INDEX, REFERENCES, CREATE ROUTINE, ALTER ROUTINE, TRIGGER` (+ `SUPER` or `log_bin_trust_function_creators = 1` for routines/triggers — `database/README.md`). Used **only** for §2, from the operator's shell, never configured in the web server. |
| First Super Admin | `ADMIN_PASSWORD='…' php bin/admin-create.php --email=… --name="…" --role=SUPER_ADMIN` (the password is read from the environment so it never lands in shell history; use a password manager). Every other staff member is invited from the admin web (Teams), gets a temporary password, and must change it at first sign-in. |
| Test-only settings | `DB_TEST_*`, `E2E_*` and lowered `ARGON2_*` values never appear on a production server. |

```sql
-- runtime account (adjust host)
CREATE USER 'adashe_app'@'10.%' IDENTIFIED BY '<from the password manager>';
GRANT SELECT, INSERT, UPDATE, DELETE, EXECUTE ON digital_adashe.* TO 'adashe_app'@'10.%';
```

---

## 2. Migrate

Migrations are **forward-only** and checksummed: an applied file is never edited (the runner refuses); fixes are a new
numbered file. MySQL DDL auto-commits, so the safety net is the backup.

1. **Announce** a short maintenance window if the release notes say the migration locks a large table.
2. **Back up** (and confirm the file is non-empty):
   ```bash
   mysqldump --single-transaction --routines --triggers --events -u adashe_owner -p digital_adashe \
     | gzip > "backup-$(date -u +%Y%m%dT%H%MZ).sql.gz"
   ```
3. **See what will run:** `DB_USERNAME=adashe_owner DB_PASSWORD=… php bin/db.php status` → only the new files show `PENDING`;
   any `CHANGED` line means an applied file was edited — stop and investigate.
4. **Run the pre-checks** written in the header of each pending file. For `0033_money_uniqueness_guards.sql`
   both queries must return **no rows**:
   ```sql
   SELECT BoardContributionId, Level, COUNT(*) FROM payout_ledger GROUP BY 1, 2 HAVING COUNT(*) > 1;
   SELECT RelatedPayoutId, COUNT(*) FROM wallet_transaction WHERE RelatedPayoutId IS NOT NULL GROUP BY 1 HAVING COUNT(*) > 1;
   ```
   A row here means a double payout / double credit already happened: do not migrate; open a security incident (§6).
5. **Migrate + seed** with the owner account: `DB_USERNAME=adashe_owner DB_PASSWORD=… php bin/db.php migrate && php bin/db.php seed`
   (seed never overwrites existing settings).
6. **Verify:** `php bin/db.php status` (nothing `PENDING`), `php bin/db.php verify` (exit 0), `curl -s https://<api>/api/v1/health` → `"status":"ok"`.
7. **If a migration fails part-way:** stop the API (maintenance page), restore the backup into the same database
   (`gunzip -c backup-….sql.gz | mysql -u adashe_owner -p digital_adashe`), redeploy the previous release, and report the failure.
   Routine/trigger migrations (`DROP … IF EXISTS` first) can simply be re-run.

`bin/db.php fresh` drops everything and is refused unless `APP_ENV` is `local`/`testing` — it is never a production tool.

---

## 3. Deploy

### 3.1 Build (CI or a build machine — not on the server)

```bash
cd backend   && composer install --no-dev --optimize-autoloader --classmap-authoritative && composer audit
cd admin-web && npm ci && npm run build          # dist/ → static hosting
cd member-web && npm ci && npm run build
```
`composer audit` and `npm audit --omit=dev` must show no high/critical issue in what ships
(`SECURITY_REPORT.md` §4 lists the accepted build-tool findings).

### 3.2 Server prerequisites (once)

| Item | Setting |
|---|---|
| PHP 8.2+ | extensions `pdo_mysql`, `sodium`, `mbstring`, `json`; `expose_php = Off`, `display_errors = Off`, `log_errors = On`, `opcache.enable = 1` |
| Web server | document root **`backend/public` only** (never `backend/`): `.env`, `vendor/`, `bin/` and `database/` must be unreachable; PHP-FPM preferred (`fastcgi_finish_request` sends the response before emails are sent) |
| TLS | HTTPS only for the API and both web apps; HTTP → HTTPS redirect. The API adds HSTS itself when `APP_URL` is https. |
| Same origin | Serve the web apps and proxy `/api/` to the PHP backend on the same host (the API sends no CORS headers by design). |
| Web app headers | For `admin-web` / `member-web`: `Content-Security-Policy: default-src 'self'; img-src 'self' data:; style-src 'self' 'unsafe-inline'; font-src 'self'; connect-src 'self'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'`, `X-Content-Type-Options: nosniff`, `Referrer-Policy: no-referrer`, SPA fallback to `index.html`. |
| Reverse proxy / load balancer | Set `TRUSTED_PROXIES` to its addresses (e.g. `10.0.0.0/8`) and make it **overwrite or append** `X-Forwarded-For`. Without it every client shares the proxy's IP: 10 logins/minute for everybody. Never `0.0.0.0/0`. |
| Scheduler | Every 15 minutes: `php bin/progression.php` (idempotent safety sweep; normal progression runs right after each placement). |

### 3.3 Release steps

1. Put the new release next to the current one (e.g. `/srv/adashe/releases/<tag>`), with `backend/.env` linked from `/srv/adashe/shared/.env` (mode 600, owned by the PHP user).
2. **Check the configuration** — must print `0 FAIL`; resolve every `WARN` or record why it is accepted:
   ```bash
   php bin/check-production-config.php
   ```
3. Run **§2 Migrate** if the release has new migrations.
4. Switch the `current` symlink to the new release and reload PHP-FPM (clears OPcache).
5. **Smoke test** (1 minute):
   ```bash
   curl -s https://<api>/api/v1/health                         # {"status":"ok",…}
   curl -s -o /dev/null -w '%{http_code}\n' https://<api>/api/docs   # 404 (docs never served in production)
   curl -sI https://<api>/api/v1/health | grep -i strict-transport   # HSTS present
   ```
   then sign in to the admin web and the member web with real accounts.
6. **Rollback:** point `current` back to the previous release and reload PHP-FPM. If the release migrated, follow §2 step 7.

A pre-production rehearsal of the acceptance journey (writes data — **never** against production):
`E2E_BASE_URL=https://staging… E2E_SUPER_EMAIL=… E2E_SUPER_PASSWORD=… E2E_ALLOW_WRITES=1 php bin/e2e-journey.php`.

### 3.4 Mobile release (Phase 8 app)

`mobile/` → set the production `API_BASE_URL` (https) in `angular.json`, `npm run build && npx cap sync`, sign in Android
Studio / Xcode. The Android upload keystore and its passwords stay in the password manager — `*.jks`, `*.keystore` and
`keystore.properties` are git-ignored. Release builds refuse plain http.

---

## 4. Rotate the JWT secret

What depends on `JWT_SECRET`: only the **15-minute access tokens** (members and staff). Refresh tokens are random values
stored hashed in the database, so they are **not** affected by a rotation.

**Routine rotation (every 90 days, or when someone with server access leaves):**

1. Generate a new secret on the server: `php -r 'echo base64_encode(random_bytes(48)), PHP_EOL;'`
2. Replace `JWT_SECRET` in `/srv/adashe/shared/.env` (never paste it anywhere else).
3. `php bin/check-production-config.php` → `JWT_SECRET  PASS`.
4. Reload PHP-FPM. Effect: every access token is refused (401) at once; the apps refresh silently and carry on —
   nobody has to sign in again (verified by `ProductionConfigTest::testRotatingTheJwtSecretInvalidatesAccessTokensButNotRefreshTokens`).

**After a suspected leak** (the secret, a server backup or `.env` may have been seen):

1. Steps 1–4 above, immediately.
2. Sign everyone out — refresh tokens are revoked as well:
   ```bash
   php bin/revoke-sessions.php --scope=all --reason="JWT secret rotated after suspected leak — incident #…" --yes
   ```
   Audited as `ALL_SESSIONS_REVOKED` (SYSTEM, with the reason and counts). Members and staff sign in again.
3. Record a security incident in the admin web (Security → New incident, severity HIGH/CRITICAL) and review
   `GET /api/v1/admin/audit-logs?from=<leak window>` for unexpected staff actions.

---

## 5. Mail configuration

The API sends email through `NotificationAdapterInterface`; the default `PhpMailAdapter` uses PHP `mail()` with inline HTML
(API-First PRD §2). So the **server's mail transport** decides delivery.

| Setting | Value |
|---|---|
| `MAIL_FROM` | an address on the cooperative's domain, e.g. `noreply@digitaladashe.ng` (the checker FAILs `.local` / invalid addresses) |
| `MAIL_FROM_NAME` / `MAIL_REPLY` | display name / the support mailbox members can reply to |
| `NOTIFY_EMAIL_ENABLED` | `true` (false silences every email — e.g. during a data migration) |
| `SECURITY_ALERT_EMAILS` | comma-separated staff addresses for CRITICAL security incidents |
| `PASSWORD_RESET_URL` | the member web reset page over https, e.g. `https://app.digitaladashe.ng/reset-password` (the API appends `#token=…`) |

**Linux (production):** install a relay so `mail()` → `/usr/sbin/sendmail` works, e.g. `msmtp-mta` (or Postfix as a
null client) pointing at the provider's SMTP submission port with TLS and an app password; set
`sendmail_path = "/usr/bin/msmtp -t -i"` in `php.ini` if not using the default path. The SMTP password lives in
`/etc/msmtprc` (mode 600), not in the application `.env`.

**Windows / Laragon (development):** Laragon → Preferences → Mail Catcher, or set `SMTP`/`smtp_port`/`sendmail_from`
in `php.ini` to a local catcher. Never point a dev machine at the production provider.

**DNS for the sending domain:** SPF including the provider, DKIM signing enabled at the provider, DMARC at least
`p=none` with reports during the pilot, then `quarantine`.

**Test after any change:**
1. Member web → *Forgot password* for a test member → the email arrives, link opens the reset page.
2. `SELECT Status, Attempts, ErrorMessage, CreatedAt FROM notification ORDER BY Id DESC LIMIT 20;` → `SENT`.
3. Rows in `FAILED` show the transport error in `ErrorMessage`; there is no automatic resend in the MVP —
   fix the transport, then ask affected members to repeat the action (e.g. forgot password).

---

## 6. Routine operations and incidents

| Situation | Action |
|---|---|
| Staff member leaves / role changes | Admin web → Teams → deactivate or change role (sessions are revoked at once; audited `STAFF_DEACTIVATED` / `STAFF_ROLE_CHANGED`). |
| Member account compromised | Admin web → Members → Suspend (existing tokens stop working immediately); then member uses *Forgot password*. |
| Suspected credential stuffing | Rate limits answer 429 automatically (10/min per IP and per phone/email). Check `audit_log` for `LOGIN_FAILED` / `ADMIN_LOGIN_FAILED` bursts; record an incident. |
| A payout looks wrong | Never edit money tables by hand. `audit_log` (`LEVEL_ADVANCED` carries the amounts; `PAYOUT_MARKED_PAID`, `REINSERTION_COMPLETED`) + `payout_ledger` + `wallet_transaction` show the full trail; the database refuses a second payout for the same BC/level and a second credit of the same payout (migration 0033). |
| Stuck progression after a crash | `php bin/progression.php` (idempotent). |
| Daily | Backup (§2 step 2 command) to off-server storage, kept 30 days; restore test monthly into a scratch database. |
| Audit export for the board | Admin web → Audit log → Export CSV (the export itself is audited; cells cannot run as spreadsheet formulas). |
