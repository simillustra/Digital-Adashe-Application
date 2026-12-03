# Phase 7 — Member Web: decisions and scope

## 1. Gate order

The Phase 7 prerequisites were not all met when this phase was built:
- Phase 5 is still `IN PROGRESS`, and `api-v1.0` is not tagged yet.
- Phase 6 is `IN PROGRESS` (its gate depends on the same tag).

The phase was built on explicit instruction.

The member web needs endpoints that `api-v1.0` does not have. They were added to the backend first: API-first, with tests, as additive changes only. The programme owner decided this on 2026-12-03 (`../backend/PHASE7_NOTES.md`). When the tag is created, it should point at the 1.0.0 contract. 1.1.0 is a strict superset of it, and `OpenApiContractTest` fails if a v1.0 operation disappears.

## 2. Non-negotiables: how they are met

| Rule | How |
|---|---|
| API-first | The 15 member operations were written and tested before any screen (`MemberApiTest`, 12 tests; full suite 201 OK). The UI types come from `openapi.yaml` (openapi-typescript), and `npm run api:check` fails on drift. |
| No business rules in the browser | Everything shown is the server's: levels, board names, statuses, partners under, amounts, eligibility. See "Business rules" below. |
| Money exactly as the PRDs | No amount is computed in the UI; `NairaPipe` only formats. The e2e asserts L2 1250 (only with HasReferred = 1), the L3 → L8 ladder, and L9 375000 − 5000 = 370000 against the server. |
| JWT 15 min + refresh 30 d, rotated | See "Token storage" below. |
| Every state change → audit_log | Done by the backend, including the new `PROFILE_UPDATED`, `PASSWORD_CHANGED`, `NOTIFICATION_READ(_ALL)` and `BENEFIT_CLAIM_SUBMITTED`. |
| No secrets in the repo | `environment.ts` holds only `apiBaseUrl: ''`. E2E credentials come from env, member passwords are random per run, and `e2e-artifacts/` is git-ignored. |

**Business rules: what the UI does and does not do**
- The UI only chooses which board to feature (the "most active": ACTIVE at the highest level).
- It maps a status to a colour.
- It draws the two child positions of a binary seat (an empty one shows as "Open").
- KYC, the payment reference, the referral code, placement and the bonus are all decided by the server. Its error is shown, in the dialog or next to the field.

**Token storage**
- The access token lives in memory only. The refresh token lives in `sessionStorage`: a reload keeps the session, and closing the tab ends it. There is no "remember me", and none is in the PRD.
- Refresh is single-flight: concurrent 401s share one refresh.
- A late 401 after logout is ignored.

## 3. Deliverables

1. **Auth**
   - Register uses the PRD fields: FullName, Phone, Email (optional), GovIdType, GovIdNumber, Password and Confirm.
   - Login takes Phone + Password, with a "Forgot password?" link.
   - The forgot-password answer is the same for every phone, so it does not reveal which numbers have accounts.
   - Reset reads `#token=` from the fragment, keeps it, and then removes it from the address bar.
   - Inline server validation, `animate__headShake` on error, a SweetAlert2 welcome, then the dashboard.
   - `returnUrl` only accepts `/app/*` paths (no open redirect).
2. **Dashboard**
   - The Position hero shows:
     - the large badge
     - "BoardName · Level"
     - Contribution + Reinsertion chips, from `GET …/status`
     - partners under
     - "View full tree"
   - KYC banner when the status is PENDING or REJECTED.
   - Quick stats: 2×2 on mobile, right under the hero; 4 across on desktop.
   - Recent activity (last 5 notifications).
   - Create-BC call to action: a header button on desktop, a FAB on mobile.
3. **My Boards + Board detail**
   - Board cards show the badge, Cycle #, chips, partners and the referral code with Copy, which shows a SweetAlert2 "Copied!" toast.
   - Filter chips (Active / Reinserted / All) scroll horizontally with snap.
   - Empty state with "Start your first board".
   - The detail page has breadcrumbs ("Boards > BC-XXXXXX > Tab"), a back button, and tabs Overview | Tree | History | Referrals (URL `?tab=`, arrow keys).
   - Creating a BC:
     - The dialog uses the PRD's SweetAlert2 wording ("This requires a new ₦5,000 contribution." is PRD copy) and collects the payment fields.
     - One `Idempotency-Key` per dialog.
     - Server errors show in the dialog, and the offending field is marked.
     - On success: "Board Contribution Created / Your new position is now active at {BoardName}."
4. **Wallet + payouts**
   - Wallet: large balance, credited and withdrawn totals, transactions filterable by type.
   - Payouts: every ledger entry with status chips, with the referral bonus and the L9 fee shown.
   - Tables at ≥ 768 px have sticky headers; below that, cards with a large amount.
5. **Benefits**
   - Catalogue grid with category art, value and "N left".
   - Claim → SweetAlert2 confirm → API → toast → "My claims" with status chips.
   - A KYC banner when not verified; the server's 403 is shown in the dialog.
6. **Notifications + Profile**
   - Notifications:
     - Unread items have a highlight, a dot and a "Unread:" prefix for screen readers.
     - Mark one, or mark all, with a toast; the bell badge follows `meta.unread`.
     - Clicking a notification opens the related screen, chosen from its `TemplateKey`.
   - Profile:
     - Read-only identity: name, phone, GovId type + last 4 digits, KYC chip.
     - Editable email and next of kin.
     - Bank details, after a SweetAlert2 confirmation that shows the new account.
     - Change password, which tells the member that other devices were signed out.
     - Logout behind a confirmation.
7. **Board tree** (`<app-board-tree rootBcUuid depth highlightUuid>`)
   - **Seats** (`<app-seat-card>`):
     - Seats show initials, a one-line name and a level chip.
     - The current user's seats (`IsYou` from the API) have a gold ring and a "You" label, and pulse once (`animate__pulse`) on first view.
     - Open seats are drawn as a dashed circle with `mdi-account-plus`.
   - **≥ 992 px**: a vertical tree (top = the board), with soft green connectors. The current user's path is drawn with a thicker line. Clicking a seat opens a side panel.
   - **< 992 px**:
     - A horizontal scroller with `scroll-snap-type: x mandatory`, one column per generation, 55–65 vh tall.
     - Seats are at least 72 px.
     - The "You" seat is scrolled into view and centred on load.
     - Tapping a seat opens a bottom sheet: name, badge, Contribution + Reinsertion chips, partners under, and "Open full board detail" (only for the member's own seats, because other members' BC detail is 404 by design).
   - A depth selector (1–4) on both layouts; it refetches `?depth=n`.
8. **Motion**
   - animate.css runs only through `Motion`.
   - Under `prefers-reduced-motion: reduce`, no animate.css class is ever added. The e2e records every class mutation and expects none. SweetAlert2 gets no `zoomIn` either. CSS also neutralises the classes.
   - One attention animation at a time.
   - Entrances run on route enter or data change only, with a 50 ms stagger.
   - The duration is 400 ms (PRD 300–400 ms; the animate.css default is 1 s).
   - Only the 9 animations used are shipped (`src/animate-subset.css`, generated, 7 kB instead of 72 kB).
9. **Safe areas and navigation**
   - `viewport-fit=cover`, plus `env(safe-area-inset-*)` on the top bar, the bottom tab bar, the FAB, the sheet, and the auth and landing pages.
   - At ≥ 992 px, a fixed sidebar; the active item has a solid green left border and a bold label.
   - Below 992 px, a 7-item bottom tab bar (64 px + inset), with a filled icon and green label when active; the sidebar is not rendered.
   - Inputs are 16 px below lg, and touch targets are at least 44 px.
   - SweetAlert2 buttons stack full-width on narrow screens.

## 4. Accessibility and performance

- axe-core reports no serious or critical WCAG 2.1 AA violations on 11 screens.
- Visible focus rings, a skip link, ARIA tabs with arrow keys, a focus trap in the sheet, and Esc closes it.
- Chips always pair text with an icon.
- Seats get their accessible name from their content.
- Muted text uses `#5C636A` instead of the PRD's `#6C757D`, because the PRD value falls under 4.5:1 on the tinted surfaces. Gold `#C9A227` is never used as text on white; buttons use dark ink on gold.
- Bundle: initial 950 kB raw / **165 kB transfer**, mostly CSS. Routes are lazy, and SweetAlert2 is loaded on first use (`import()`).

## 5. Deliberately not built

These are not Phase 7 deliverables, or no endpoint exists. No endpoint was invented for them.

- **"Download statement (PDF from backend)"** (Web PRD §7.6): no endpoint in any PRD. This is open question Q22.
- **Charts** (optional in the PRD), **pull-to-refresh** (optional), and an **offline service worker** ("if later added").
- **Illustrated avatars and photos** (PRD: "until real photos exist"): initials avatars are used. The level badges are inline SVGs per §6.1.
- **Level-up celebration** (`animate__tada` "once on graduation toast"): the API has no event stream. It can be added when one exists.
- A **benefit claim quantity picker**: the API accepts `Quantity`, but the UI claims 1, as the PRD flow implies.

## 6. Open questions for the gate review

| # | Question |
|---|---|
| Q2 (Phase 1/4) | `referral_event.BonusPaid` is never set. The member web shows the L2 bonus from the payout ledger (`meta.referral_bonus`) instead. |
| Q21 (Phase 5) | Member benefit endpoints were decided by the owner on 2026-12-03 (KYC VERIFIED required). Should the Benefits PRD be updated to match? |
| Q22 (new) | Should a member statement PDF endpoint be specified (Web PRD §7.6)? |
| Q23 (new) | Should members be able to edit their address, date of birth or state of residence? (The schema has them; Web PRD §7.9 lists only email, next of kin and bank.) |

## 7. Evidence

All under `../evidence/phase7/`:

- `phpunit_full.txt`: 201 OK
- `phpunit_member_api.txt`: testdox
- `openapi_additive_check.txt`
- `unit-tests.log`: 37/37
- `e2e.log`: 30/30
- `build.log`
- `api-check.log`
- `screenshots/`: desktop 1366 px ×20, mobile 375 px ×6
