# Member Web (Phase 7)

The Angular 20 member app for Digital Adashe, built with Bootstrap 5.3, animate.css, SweetAlert2, @mdi/font and Inter (self-hosted).

- It talks only to the API described by `../backend/openapi/openapi.yaml`. That is `api-v1.0` plus the additive member endpoints of Phase 7, see `../backend/PHASE7_NOTES.md`.
- No business rules live in the browser. Levels, statuses, amounts, eligibility and placement all come from the server.
- PRDs: `../docs/Digital_Adashe_Web_PRD.docx` and `../docs/Digital_Adashe_Web_PRD_Responsive_Mobile.docx`.
- Decisions: `PHASE7_NOTES.md`.

## Requirements

- Node.js 20.19+ or 22.12+ and npm.
- The backend running (`cd ../backend && php bin/db.php migrate && composer serve` → http://localhost:8080), with the Phase 7 migration `0032` applied.
- Backend `.env`: `PASSWORD_RESET_URL=http://localhost:4300/reset-password`, so emailed reset links open this app.

## Install and run

```bash
npm install
npm start                # http://localhost:4300  (/api is proxied to :8080 — proxy.conf.json)
```

Routes (Web PRD §3.1):

- `/` landing (also `/about`, `/how-it-works`)
- `/login`, `/register`, `/forgot-password`, `/reset-password`
- `/app/dashboard`, `/app/boards`, `/app/boards/:uuid?tab=overview|tree|history|referrals`
- `/app/wallet`, `/app/payouts`, `/app/referrals`, `/app/benefits`, `/app/notifications`, `/app/profile`

Every `/app/*` route needs a session. Without one the app goes to `/login?returnUrl=…`.

## API types (from the contract only)

```bash
npm run api:generate     # openapi.yaml → src/app/core/api/schema.d.ts (openapi-typescript)
npm run api:check        # fails if schema.d.ts is out of date (use in CI)
```

`src/app/core/api/types.ts` only aliases the generated schema. `member-api.ts` has one method per operation.

## Tests

```bash
npm test                 # unit tests, Karma + Chrome (watch)
npm run test:ci          # one headless run (no sandbox — CI containers)
```

The unit tests cover:

- auth: memory access token, rotating refresh token, one shared refresh, silent 401, global SweetAlert2 error rules
- guards and `returnUrl` safety
- tree slots: open seats, "You" path, depth
- the motion gate (reduced motion → no animate.css class)
- chips and badges
- helpers

### End-to-end (Playwright, real backend)

> ⚠️ Global setup **creates members, KYC approvals, Board Contributions, payouts (batch + mark paid), an L9 reinsertion and benefit items**. Run it only against a throwaway database.

1. Prepare the backend on a fresh local database:

   ```bash
   cd ../backend
   php bin/db.php fresh --force
   ADMIN_PASSWORD='<pw>' php bin/admin-create.php --email=super@e2e.test --name="E2E Super" --role=SUPER_ADMIN
   ```

   For this run only, set in `.env`:
   - `RATE_LIMIT_AUTH_PER_MINUTE=200` and `RATE_LIMIT_API_PER_MINUTE=1000` — the suite signs the same members in many times a minute
   - `PASSWORD_RESET_URL=http://localhost:4300/reset-password`

   Then run `composer serve`.
2. Start the app: `npm start`.
3. Run the suite:

   ```bash
   npx playwright install chromium        # once
   E2E_SUPER_EMAIL=super@e2e.test E2E_SUPER_PASSWORD='<pw>' npm run e2e
   npm run e2e:report
   ```

There are 30 scenarios, at desktop 1366 px and at mobile 375 px:

- register, login, forgot/reset password, `returnUrl` and open-redirect safety, logout confirm
- the Position hero equals `GET …/status`
- referral copy shows the "Copied!" toast, and the code is on the clipboard
- tree: "You" highlighted, open seats, depth selector, side panel
- history and referrals, including the L2 bonus PAID
- creating a BC: the KYC error and the payment-reference error show in the dialog, then the success dialog
- wallet and payouts: 1250 for the referral bonus; the L9 ladder 375000 − 5000 = 370000
- benefit claim, and the KYC-pending refusal
- notifications: mark one read, mark all read, the bell badge
- profile, bank details confirmation, change password
- reduced motion: no animate.css class at all
- axe WCAG 2.1 AA on 11 screens
- 375 px:
  - bottom tab bar
  - one-tap destinations
  - touch targets ≥ 44 px, inputs ≥ 16 px
  - tree scroll-snap, with "You" centred
  - bottom sheet
  - full-width dialog buttons

Screenshots are written to `e2e-artifacts/screenshots/`. Member passwords are random per run and stored only in `e2e-artifacts/state.json`. Both are git-ignored.

## Build

```bash
npm run build            # → dist/member-web/browser
npm run animate:subset   # regenerate src/animate-subset.css after changing the animations used (only 9 are shipped)
```

Serve the build from the same origin as the API, or put the API behind `/api` with a reverse proxy. Recommended headers:

- `Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; font-src 'self'; connect-src 'self'; frame-ancestors 'none'`
- `Referrer-Policy: no-referrer`
- `X-Content-Type-Options: nosniff`

Critical-CSS inlining is off, so `script-src 'self'` holds.

## Layout

```
src/app/core/api        generated schema, typed client, HttpContext flag for errors the caller shows itself
src/app/core/auth       AuthService (memory access token, sessionStorage refresh), interceptor, guards
src/app/core/layout     shell: top bar, sidebar ≥ 992 px, bottom tab bar < 992 px, unread badge
src/app/core/tree       <app-board-tree>, <app-seat-card>, bottom sheet / side panel
src/app/core/ui         level badge, status chip, copy button, page header, stat card, states, SweetAlert2, motion gate
src/app/features/*      landing, auth, dashboard, boards (+ create), wallet, payouts, referrals, benefits, notifications, profile
e2e/                    Playwright specs + global setup
```
