# Digital Adashe — Database (Phase 1)

MySQL 8 schema for the Digital Adashe Cooperative, built from
`docs/Digital_Adashe_Full_PRD_Database_Schema.docx` (v1.0).

```
database/
  migrations/   0001–0021  tables, FKs, indexes, functions, views, procedures, triggers
  seeds/        0001_system_setting.sql   (PRD §7 values)
  verify/       verify_phase1.sql         (35 PASS/FAIL checks, read-only)
  PHASE1_NOTES.md                         design notes, PRD deviations, open questions
bin/db.php                                runner: migrate | seed | verify | status | fresh
tests/Integration/Database/Phase1DatabaseTest.php   25 PHPUnit tests against a *_test DB
```

## Requirements

- MySQL **8.0.16+** (CHECK constraints are enforced from 8.0.16). Tested on 8.0.46.
- PHP 8.2 with `pdo_mysql` (Laragon ships both).
- A **migration account with SUPER**, or `log_bin_trust_function_creators = 1`.
  MySQL 8 enables binary logging by default, and then creating stored functions and
  triggers needs SUPER (error 1419). Laragon's `root` has it. The day-to-day
  **runtime** app account (Phase 2+) does **not** need SUPER and should not have it.

## 1. Create the databases (once)

Laragon → *Database* (HeidiSQL) or `mysql -u root`:

```sql
CREATE DATABASE digital_adashe      CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE DATABASE digital_adashe_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

## 2. Configure

```bash
cd backend
cp .env.example .env      # then set DB_USERNAME / DB_PASSWORD (Laragon default: root / empty)
```

Real environment variables override `.env`, so you can also do one-offs:
`DB_DATABASE=digital_adashe_test php bin/db.php migrate`.

## 3. Migrate + seed

```bash
php bin/db.php migrate    # applies pending migrations, recorded in schema_migration
php bin/db.php seed       # system_setting — idempotent, never overwrites existing values
php bin/db.php status     # applied / PENDING / CHANGED per file
```

Composer aliases (same commands): `composer db:migrate`, `composer db:seed`,
`composer db:verify`, `composer db:status`.

Migrations are **forward-only**: if an applied file is edited, `migrate` refuses
(checksum mismatch). Add a new numbered file instead.

MySQL DDL auto-commits, so a migration that fails part-way is not rolled back.
Routine/trigger migrations (0018–0021) start with `DROP … IF EXISTS` and can simply
be re-run. For a failed table migration on a local DB, use `fresh`.

## 4. Verify (Phase 1 gate)

```bash
php bin/db.php verify     # exit 0 = all PASS, exit 1 = any FAIL
```

Headline checks: `fn_GetPayoutAmount('L9') = 375000.00`,
`fn_GetPayoutAmount('L2') = 1250.00`, L9 net = 370000.00, every level L3–L8,
seed == function, 17 tables, 7 views, 5 functions, 7 procedures, PRD §6 indexes.

Without PHP: `mysql -u root digital_adashe < database/verify/verify_phase1.sql`

## 5. Run the database tests

Set `DB_TEST_*` in `backend/.env` (Laragon: `DB_TEST_USERNAME=root`, empty password), start MySQL, then:

```bash
composer test               # or: composer test:integration
```

Nothing else to prepare: before the first DB test, the suite (`tests/Support/TestDatabase.php`)
creates `DB_TEST_DATABASE` if it does not exist and rebuilds it with `bin/db.php fresh --force`
(all migrations + seeds), once per run. Safety: it refuses any name that does not end in `_test`.
`DB_TEST_SKIP_PROVISION=1` skips the rebuild.

If provisioning fails you get one clear message (MySQL unreachable, or the account lacks SUPER for
functions/triggers) instead of a wall of "table not found" errors.

## `fresh` (local only)

`php bin/db.php fresh --force` drops every table, view and routine in `DB_DATABASE`, then
migrates and seeds. It refuses unless `APP_ENV` is `local` or `testing` and `--force` is passed.

## Using the plain mysql client instead of the runner

Every file is valid `mysql` client input (`DELIMITER` blocks included):

```bash
for f in database/migrations/*.sql database/seeds/*.sql; do mysql -u root digital_adashe < "$f"; done
```

(This path does not record `schema_migration` rows. Use one path per database.)
