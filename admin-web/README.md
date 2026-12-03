# Admin Web (Phase 6)

Angular 20 admin console for Digital Adashe: Bootstrap 5, `@mdi/font` and SweetAlert2.
It talks only to the admin API described by the frozen `../backend/openapi/openapi.yaml`.
It holds no business rules: amounts, statuses, eligibility and permissions all come from the server.

PRDs: `../docs/Digital_Adashe_Admin_Web_PRD.docx`, `../docs/Digital_Adashe_Admin_UI_Interaction_States.docx`.
Design decisions and scope: `PHASE6_NOTES.md`.

## Requirements

- Node.js 20.19+ or 22.12+ (Angular 20) and npm
- The backend running locally (`cd ../backend && composer serve` → http://localhost:8080)

## Install and run

```bash
npm install
npm start                # ng serve on http://localhost:4200
```

`proxy.conf.json` forwards `/api` to `http://localhost:8080`, so the browser sees a single origin.
In production, serve `dist/admin-web/browser` from the same origin as the API (or put the API behind `/api` with a reverse proxy).
No CORS is needed, and the app needs no environment-specific build.

First Super Admin (backend, once per database):

```bash
cd ../backend
ADMIN_PASSWORD='<a strong password>' php bin/admin-create.php --email=you@example.org --name="Your Name" --role=SUPER_ADMIN
```

Every other staff user is invited from **Staff users**. The temporary password is shown once, and the user must change it at first sign-in.

## API types (from the frozen OpenAPI only)

```bash
npm run api:generate     # openapi.yaml → src/app/core/api/schema.d.ts (openapi-typescript)
npm run api:check        # fails if schema.d.ts is out of date with openapi.yaml (use in CI)
```

`src/app/core/api/types.ts` only aliases the generated schema; there are no hand-written DTOs.
`admin-api.ts` has one method per operation the UI uses.

## Tests

```bash
npm test                 # unit tests, Karma + Chrome (watch mode)
npm run test:ci          # single headless run (no sandbox, also for CI containers)
```

Unit tests cover:

- auth: memory access token, refresh token rotation, one retry on 401, `PASSWORD_CHANGE_REQUIRED`
- guards
- menu visibility for each role and the home route
- the API error mapping
- status chips
- the Payouts page actions, which follow permissions and the API status

### End-to-end tests (Playwright, real backend)

> ⚠️ The e2e setup **creates staff users, members, Board Contributions and payouts**. Run it only against a throwaway database, never against shared or production data.

1. Backend on a fresh local database:

   ```bash
   cd ../backend
   php bin/db.php fresh --force
   ADMIN_PASSWORD='<pw>' php bin/admin-create.php --email=super@e2e.test --name="E2E Super" --role=SUPER_ADMIN
   ```

   Set `RATE_LIMIT_AUTH_PER_MINUTE=200` in the backend env for the run, because the suite signs in many times a minute.
   Then run `composer serve`.
2. `npm start`
3. Run the suite:

   ```bash
   npx playwright install chromium        # once
   E2E_SUPER_EMAIL=super@e2e.test E2E_SUPER_PASSWORD='<pw>' npm run e2e
   npm run e2e:report                     # HTML report
   ```

The suite runs on two viewports: desktop at 1366×900 and mobile at 375×812. It covers:

- login and the dashboard KPIs, compared against `GET /admin/dashboard`
- KYC approve and reject
- batch-run and mark-paid, each behind a confirm
- bulk selection
- menus for each role
- staff invite and the forced password change
- audit log filters and CSV export
- axe-core WCAG 2.1 AA checks on every screen
- the 375 px off-canvas menu, card tables and ≥44 px touch targets

Screenshots go to `e2e-artifacts/screenshots/`. Staff passwords are random per run and stored only in `e2e-artifacts/state.json`.
Both are git-ignored.

## Build

```bash
npm run build            # → dist/admin-web/browser
```

Recommended response headers when hosting:

- `Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; font-src 'self'; connect-src 'self'; frame-ancestors 'none'`
- `Referrer-Policy: no-referrer`
- `X-Content-Type-Options: nosniff`

## Layout

```
src/app/core/api       generated schema + typed client
src/app/core/auth      AuthService, interceptor (refresh once), guards
src/app/core/layout    shell: top bar, sidebar (≥992 px) / off-canvas (<992 px)
src/app/core/ui        shared states: skeleton, empty, error, status chip, pager, filter panel, Swal service
src/app/features/*     dashboard, identities + KYC queue, board-contributions, payouts, audit-log, staff, auth
e2e/                   Playwright specs + global setup
```
