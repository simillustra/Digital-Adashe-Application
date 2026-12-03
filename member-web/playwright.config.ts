import { defineConfig, devices } from '@playwright/test';

/**
 * Member web end-to-end tests against the REAL backend (no mocks).
 *   1. backend:   cd ../backend && composer serve        (fresh local database + one SUPER_ADMIN — README "End-to-end tests")
 *   2. web:       npm start                               (http://localhost:4300, /api proxied to :8080)
 *   3. tests:     E2E_SUPER_EMAIL=… E2E_SUPER_PASSWORD=… npm run e2e
 * Global setup builds the data through the API (members, KYC, Board Contributions, a paid L2 bonus, an L9 reinsertion).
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
    baseURL: process.env['E2E_BASE_URL'] ?? 'http://localhost:4300',
    trace: 'retain-on-failure',
    screenshot: 'only-on-failure',
    permissions: ['clipboard-read', 'clipboard-write'],
  },
  projects: [
    { name: 'desktop', testIgnore: /mobile\.spec\.ts/, use: { ...devices['Desktop Chrome'], viewport: { width: 1366, height: 900 } } },
    { name: 'mobile-375', testMatch: /mobile\.spec\.ts/, use: { ...devices['iPhone 13 mini'], browserName: 'chromium', viewport: { width: 375, height: 812 } } },
  ],
});
