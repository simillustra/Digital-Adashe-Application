# Digital Adashe — Mobile app (Phase 8)

Ionic 8 · Angular 20 (standalone, signals) · Capacitor 8 · @mdi/font · SweetAlert2 (`heightAuto: false`).
Same API as the member web (`backend/openapi/openapi.yaml` 1.1.0; contract frozen at `api-v1.0`, additive only).
PRD: `../docs/Digital_Adashe_Mobile_PRD.docx`. Design notes, decisions and open questions: [`PHASE8_NOTES.md`](PHASE8_NOTES.md).

## Run in a browser (fastest loop)

```bash
cd ../backend && composer serve          # API on http://localhost:8080
cd ../mobile && npm ci && npm start      # http://localhost:4400, /api proxied to :8080
```

In a browser there are no native plugins: tokens go to `sessionStorage` (never `localStorage`), biometrics and push are
switched off, haptics are no-ops. Use Chrome DevTools device mode (≈ 412 × 860).

## Native builds

Prerequisites: Android Studio (SDK 35, JDK 21) for Android; Xcode 16 on macOS for iOS. Nothing secret is baked into the
app — only where the API lives (`angular.json` → `define`).

### Android emulator → local backend

```bash
cd ../backend && composer serve                 # the emulator reaches the host at 10.0.2.2
cd ../mobile
npm run build:android-emulator                  # ng build (API_BASE_URL=http://10.0.2.2:8080) + cap sync android
npx cap open android                            # Run ▶ on an emulator (or: npx cap run android)
```

Plain `http://` works **only in debug builds** (`android/app/src/debug/res/xml/network_security_config.xml` allows
10.0.2.2 / localhost). Release builds refuse cleartext: set `API_BASE_URL` to the **https** API.

On a physical phone use your PC's LAN address: add a configuration in `angular.json` (copy `android-emulator`, change
`API_BASE_URL`) and add that IP to the debug network config; make sure Windows Firewall lets port 8080 in.

### iOS simulator

```bash
npm run build:ios-simulator && npx cap open ios   # API_BASE_URL=http://localhost:8080 (ATS: local networking only)
```

### Other builds

| Command | What |
|---|---|
| `npm run build` | production web build → `www/` |
| `npm run cap:sync` | copy `www/` + plugins into `android/` and `ios/` |
| `npx capacitor-assets generate` | icons + splash from `assets/` |

## Tests

```bash
npm run test:ci                       # unit (Karma, headless Chrome) — 23 specs
E2E_SUPER_EMAIL=… E2E_SUPER_PASSWORD=… npm run e2e   # Playwright at phone size against the REAL backend (no mocks)
npm run api:check                     # generated API types still match openapi.yaml
```

E2E needs a throwaway local database with one SUPER_ADMIN (same set-up as `member-web/README.md` → End-to-end tests);
global setup builds the scenario through the API. Native-only behaviour (Keychain/Keystore, biometric prompt, haptics,
push, hardware back) is unit-tested with fake plugins and listed in the on-device checklist (`PHASE8_NOTES.md` §6).

## Security

- Access token: memory only. Refresh token: iOS Keychain / Android Keystore via `@aparajita/capacitor-secure-storage`
  (`whenUnlockedThisDeviceOnly`, not synced). Capacitor Preferences holds only non-secret flags.
- Logout ends the server session and clears secure storage (tokens, biometric flag, cached dashboard, push token).
- Optional biometric unlock, offered once after the first login; enabling it needs one successful check.
- `android:allowBackup="false"`; deep links accept only known screens and validated UUIDs.
