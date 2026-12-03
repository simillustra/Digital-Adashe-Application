# Phase 6 — Admin Web: decisions and scope

## Gate order (read first)

The Phase 6 prerequisites were not met when this phase was built:

- Phase 5 is not yet `PASSED` in `PROGRESS.md`.
- The `api-v1.0` tag does not exist yet.

The phase was built on explicit instruction anyway, against `backend/openapi/openapi.yaml` exactly as it stood at the end of Phase 5. No change was made to the OpenAPI file or to the backend.

Before Phase 6 can be `PASSED`:

1. Pass the Phase 5 gate and create the tag: `git tag -a api-v1.0 -m "Frozen admin + member API"`.
2. Run `npm run api:check` in `admin-web/`. It must print `✔ API types match openapi.yaml` at that tag.

## Non-negotiables: how they are met

| Rule | How |
|---|---|
| API client from the frozen `openapi.yaml` only | `npm run api:generate` uses openapi-typescript to write `schema.d.ts`. `types.ts` only aliases generated types; there are no hand-written DTOs. `npm run api:check` fails the build if the types drift. |
| No business rules in Angular | The UI renders fields exactly as the API returns them. Money is never computed: there are no amount constants and no fee or net arithmetic, and `NairaPipe` only formats numbers. Actions (approve, mark paid, …) show only when the server's status and the user's permissions allow them. The server still validates every action, and the UI shows the server's error if it refuses. |
| RBAC | Menu items, routes and buttons are driven by the `Permissions` list from `GET /admin/auth/me`, the same map the backend enforces in `RequirePermissionMiddleware`. No role names are hard-coded for access. A route the user may not open redirects to `/forbidden`, and the API would answer 403 anyway. |
| JWT 15 min + rotating refresh | The access token lives only in memory. The refresh token lives in `sessionStorage`, so it is gone when the tab closes and never sits in `localStorage`. Refresh is single-flight: on a 401 the client refreshes once, then retries the request once; a second failure signs the user out. The refresh token rotates on every use, as the server requires. |
| Every state-changing action is audited | Done by the backend. The UI shows the Audit log. Mark-paid is idempotent by `PaymentReference`, as the API defines it, and the UI reports a replay (`Idempotent-Replayed: true`) as "already paid" instead of a second success. |
| No secrets in the repo | `environment.ts` contains only `apiBaseUrl: ''`. E2E credentials come from `E2E_SUPER_EMAIL` / `E2E_SUPER_PASSWORD`, and staff passwords are random per run. `e2e-artifacts/` is git-ignored. |

## Deliverables

1. **Login**:
   - API error messages are shown inline.
   - A forced password change happens at first sign-in (`PASSWORD_CHANGE_REQUIRED`).
   - The session survives a reload.
   - Sign-out revokes the refresh token on the server.
2. **Dashboard**:
   - Shows the KPI cards and "action required" counts from `GET /admin/dashboard`, plus the latest audit entries.
   - The e2e test compares every KPI with the API response.
3. **Personal Identities + KYC queue**:
   - The list has filters kept in the URL. The KYC queue is the same screen preset to `KycStatus=PENDING`.
   - Detail shows profile, bank details, next of kin, BCs, wallet and notifications, with a sticky decision bar.
   - Approve uses a Swal confirm. Reject uses a Swal with a required reason, validated by the server.
   - Suspend, re-activate and close are available.
4. **Board Contributions**: list with filters; detail with the read-only 2-generation tree, payouts and audit history.
5. **Payouts**:
   - Status pills and filters.
   - Run payout batch, behind a confirm.
   - Mark paid, behind a confirm that requires a payment reference; available on READY rows only and with `payout.mark_paid`. Bulk mark paid is available too.
   - CSV export, with `report.finance`.
6. **Audit log**: filters for date, actor type, action and entity; expandable before/after JSON; CSV export.
7. **Staff users** (with `staff.read` / `staff.write`, i.e. Super Admin):
   - Invite: the temporary password is shown once, with a copy button.
   - Change role, deactivate or activate, reset password.
   - A user cannot deactivate or demote themselves; the server enforces this and the UI hides the controls.
8. **Menu hidden by role**: covered by unit tests for each of the 7 roles and by e2e tests. A role with no Phase 6 module (RISK_MANAGER, MEMBER_WELFARE) lands on a Welcome page.
9. **UI states**:

   | State | Implementation |
   |---|---|
   | Default / Hover | Hover only on `(hover: hover)` devices |
   | Focus | 2 px `:focus-visible` ring |
   | Active | — |
   | Loading | Skeletons, plus in-button spinners with `aria-busy` |
   | Disabled | Buttons are disabled while a request is pending, so nothing is submitted twice |
   | Empty | Icon + text + action |
   | Error | Inline field errors from 422 `details`; page-level error with Retry; "Connection lost" for network errors |
   | Selected | `table-row-selected` + bulk bar; Esc clears |

   - Status chips always show text plus an icon, never colour alone.
   - axe-core (WCAG 2.1 AA) reports no serious or critical issues on any screen. The warning amber and the nav captions were darkened to reach 4.5:1.
10. **Responsive**:
    - At ≥992 px, a fixed 256 px sidebar.
    - Below 992 px:
      - an off-canvas menu with focus trap, Esc to close and a backdrop
      - tables become cards, and filters collapse behind a button
      - action bars stick to the bottom (safe-area aware)
      - inputs use 16 px text so iOS does not zoom
    - All touch targets are ≥44 px, as the e2e checks at 375 px.

## Deliberately not built in Phase 6

These are outside the Phase 6 deliverables, or the frozen API has no endpoint for them. No API was invented.

- Global search, the notification bell, dashboard charts and trends (no endpoint).
- Force-advance, matrices, risk incidents, benefits, security, settings and the roles screens. The API exists for these, but they are not Phase 6 deliverables. Users who hold those permissions simply do not see the modules yet.
- A role editor: roles are fixed in `Permissions.php`, and there are no custom roles.
- Impersonation, and manual contribution confirmation.

## Other decisions

- **SweetAlert2** is used for every confirm, success and error dialog: themed, keyboard-accessible, and with focus returned to the trigger. Temporary passwords use a dedicated "shown once" dialog.
- **Same-origin deployment**: the dev proxy sends `/api` to `:8080`, and production serves the app beside the API. No CORS, no tokens in URLs.
- **Strict CSP**: Angular's critical-CSS inlining is disabled in production. Its `onload` handler would otherwise be blocked by `script-src 'self'`. The recommended headers are in `README.md`.
- **Playwright** is pinned to 1.63 to match the CI browser build. Bump it together with `npx playwright install`.

## Evidence

All under `../evidence/phase6/`:

- `e2e.log`: 22/22 passed
- `unit-tests.log`: 27/27 passed
- `build.log`
- `api-check.log`
- `screenshots/`: desktop 1366 px and mobile 375 px
