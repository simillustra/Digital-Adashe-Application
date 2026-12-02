# PHASE 0 — Foundation

```text
# TECH (this phase)
- PHP 8.2+, Composer
- Monorepo layout only (no business logic)

# SOURCE OF TRUTH (attached)
- None required (or concept one-pager only)
- PROGRESS.md Phase 0 checklist

# DELIVERABLES FOR THIS PHASE
1. Confirm monorepo folders: /backend, /docs, /admin-web, /member-web, /mobile
2. backend/composer.json (PHP 8.2), phpunit.xml, .env.example (DB, Redis, JWT, MAIL_*), .gitignore
3. backend/src structure: Domain, Application, Infrastructure, Http, Notifications
4. tests/Unit and tests/Integration folders
5. README: install, test, serve (no migrate yet)

# DEFINITION OF DONE
- composer install succeeds
- PHPUnit runs (zero tests OK)
- No secrets in repo
- PROGRESS.md Phase 0 Evidence can be filled
```
