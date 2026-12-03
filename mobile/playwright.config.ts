import { defineConfig, devices } from '@playwright/test';

/**
 * Mobile app end-to-end tests — the web build of the Ionic app at phone size, against the REAL backend (no mocks).
 *   1. backend:   cd ../backend && composer serve        (fresh local database + one SUPER_ADMIN — README "End-to-end tests")
 *   2. app:       npm start                               (http://localhost:4400, /api proxied to :8080)
 *   3. tests:     E2E_SUPER_EMAIL=… E2E_SUPER_PASSWORD=… npm run e2e
 * Native-only behaviour (Keychain/Keystore, biometrics, haptics, push) is covered by unit tests with fake plugins and the
 * on-device checklist in PHASE8_NOTES.md.
 */
export default defineConfig({
  testDir: './e2e',
  outputDir: './e2e-artifacts/test-output',
  globalSetup: process.env['E2E_SKIP_SETUP'] ? undefined : './e2e/global-setup.ts',
  fullyParallel: false,
  workers: 1,
  retries: 0,
  timeout: 60_000,
  expect: { timeout: 10_000 },
  reporter: [['list'], ['html', { outputFolder: 'e2e-artifacts/report', open: 'never' }], ['json', { outputFile: 'e2e-artifacts/results.json' }]],
  use: {
    baseURL: process.env['E2E_BASE_URL'] ?? 'http://localhost:4400',
    trace: 'retain-on-failure',
    screenshot: 'only-on-failure',
    permissions: ['clipboard-read', 'clipboard-write'],
  },
  projects: [
    { name: 'android-412', use: { ...devices['Pixel 7'], browserName: 'chromium', viewport: { width: 412, height: 860 } } },
  ],
});
