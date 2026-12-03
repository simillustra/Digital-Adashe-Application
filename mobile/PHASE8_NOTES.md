# Phase 8 — Mobile: notes for the gate review

## 1. Scope and status

The whole Phase 8 deliverable list is built. No backend or contract change: the app uses only `openapi.yaml` 1.1.0
(the `api-v1.0` operations + the additive member operations from Phase 7), checked by `npm run api:check`.

**Verified in the build sandbox:** production build within budgets, 23/23 unit specs, 15/15 Playwright e2e (run twice)
against the real backend at phone size, `cap add android` / `cap add ios` / `cap sync`.
**Not verified in the sandbox:** the native Android/iOS build and an emulator boot (deliverable 10). The sandbox cannot
reach Google's Maven, Gradle or Maven Central and has no KVM, so Gradle fails while downloading its own distribution
(`evidence/phase8/android-gradle-sandbox.log`). That step needs a run on your machine — §6.

**Dependency note:** `PROGRESS.md` still shows Phases 5–7 as IN PROGRESS. Phase 8 was built on your explicit
instruction. The `api-v1.0` tag exists, and the app only uses operations that are in it or were added after it.

## 2. Versions

| Package | Version | Why |
|---|---|---|
| @ionic/angular | ^8.8 | PRD: Ionic 8 |
| Angular | 20 | PRD |
| Capacitor (core, cli, android, ios + official plugins) | 8.x | PRD says "6+"; 9 came out on 2026-11-30 and the plugins below don't support it yet |
| @aparajita/capacitor-secure-storage | 8.0.1 | Keychain / Keystore (Capacitor Preferences is not encrypted) |
| @aparajita/capacitor-biometric-auth | 10.0.0 | optional biometric unlock |
| @capacitor/assets | 3 (dev) | icons and splash |

## 3. Deliverables → where

| # | Deliverable | Implementation | Evidence |
|---|---|---|---|
| 1 | Tabs Home · Boards · Wallet · Benefits · Profile | `pages/tabs/tabs.ts` (mdi icons, labels always shown) | screenshots 10, 13, 20, 22, 23 |
| 2 | Login / register; optional biometric prompt after the first login | `pages/auth/*`, `core/auth/session-flow.ts`, `biometric.service.ts`, `pages/auth/lock.ts` | e2e 01; unit `BiometricService` |
| 3 | Home position hero | `pages/home` — hero badge 100 px (PRD ≥ 88), contribution and reinsertion chips, partners, View tree; 2×2 stats; recent activity; pull to refresh | e2e "live position hero" (values compared with the API) |
| 4 | Boards + FAB create BC (Swal confirm) | `pages/boards/boards.ts`, `core/ui/create-board.ts` — PRD text "Create Board Contribution?" / "This requires a ₦5,000 contribution.", then payment form, Idempotency-Key, success haptic + toast | e2e "FAB → … BC created end-to-end" (API count checked) |
| 5 | Board detail + horizontal snap tree; seat tap → bottom sheet | `pages/boards/board-detail.*`, `core/tree/board-tree.ts` — one snap column per generation, seats 72 px, "You" gold ring, `ion-modal` sheet at 55 % / 90 % | e2e "tree snaps…"; screenshots 14, 15 |
| 6 | Wallet; Benefits; Profile (logout clears secure storage) | `pages/wallet`, `pages/benefits`, `pages/profile/*` | e2e 03, e2e "logout…"; unit "logout … clears secure storage" |
| 7 | Secure tokens; haptics; native Share/Copy | `core/native/secure-store.ts`, `feedback.service.ts` | unit `SecureStore` (native options, never localStorage); e2e copy → clipboard |
| 8 | Offline banner + cached dashboard (read-only) | `network.service.ts`, `dashboard-cache.ts`, `auth.service.ts` (offline restore), interceptor blocks non-GET requests offline | e2e 04 (both cases); unit interceptor and offline restore |
| 9 | Push registration hooks (provider stubbed) | `core/native/push.service.ts` — permission asked in context, once; `register()` only when `PUSH_ENABLED`; tap → screen | unit `PushService`, `pushTarget` |
| 10 | Emulator/device build boots and authenticates | `android/`, `ios/`, `npm run build:android-emulator` | **pending on your machine (§6)** |

## 4. Decisions (no new business rules)

1. **Token storage.** The access token stays in memory. The refresh token goes to the Keychain/Keystore with
   `whenUnlockedThisDeviceOnly` and no iCloud sync. Refresh tokens rotate on every use (server rule). Biometric unlock
   does not replace the token: it only gates resuming the stored session.
2. **Offline.** When the network fails, the last dashboard (kept in secure storage, because it is the member's
   financial summary) is shown read-only under the banner. Every state-changing request is refused before it leaves the
   device ("nothing was sent"). Reads still go out so screens recover by themselves.
3. **Push.** No PRD defines an endpoint or table for device tokens, so none was invented. Tokens go through
   `PushTokenSink`; the default `DeviceOnlyPushTokenSink` keeps them on the device. **Open question Q24:** add
   `POST /me/devices` (additive) when the push provider is chosen. Then swap the sink, with no other change.
   `register()` stays off (`PUSH_ENABLED=false`) because Android crashes without `google-services.json`.
4. **HTTP.** `CapacitorHttp` is enabled, so native requests are not subject to WebView CORS. The API origin is a
   build-time constant. Cleartext http is allowed only in debug builds (Android) and for local networking (iOS ATS).
5. **Deep links.** The `digitaladashe://` scheme accepts known screens and validated UUIDs only; anything else opens
   Home. Signed-out users go through login or unlock first.
6. **Android back button.** Ionic pops pages and overlays. On a root tab, back goes to Home; on Home or Login, it
   leaves the app.
7. **Reduced motion.** Ionic animations, SweetAlert2 animations and CSS transitions are turned off when the OS asks.
8. **SweetAlert2 offline.** The dialog library is fetched at start-up, so the "You are offline" dialog works even if no
   dialog was opened before the connection dropped (this was found by e2e).

## 5. Known limits

- Phone-sized web e2e covers the app logic. Native plugin behaviour is covered by fakes in unit tests plus the checklist
  below.
- The privacy-policy URL (store requirement) is empty until you publish the policy: set `PRIVACY_POLICY_URL` per build.
- The icon and splash are a simple generated brand mark (`assets/`). Replace them with final artwork and run
  `npx capacitor-assets generate`.

## 6. On-device checklist (deliverable 10 — please run and attach screenshots)

1. `cd backend && composer serve`, then `cd mobile && npm ci && npm run build:android-emulator && npx cap run android`.
2. The app boots to the welcome screens → Skip → log in as a member → Home shows the same values as the member web.
3. Boards → **+** → Continue → Cash → Create → success haptic + toast → the new board is listed.
4. Board → Tree → swipe the generations → tap a seat → the bottom sheet opens. Hardware back closes the sheet.
5. Referral **Share** opens the Android share sheet. **Copy** gives a toast.
6. Profile → enable biometrics (needs an enrolled fingerprint on the emulator) → kill the app → reopen → Unlock.
7. Airplane mode → banner + cached Home. **+** is refused with "You are offline". Back online → the banner goes.
8. Profile → Sign out → reopen the app → login screen (the stored session is gone).
9. Optional: `adb shell am start -a android.intent.action.VIEW -d "digitaladashe://wallet"` opens Wallet.
