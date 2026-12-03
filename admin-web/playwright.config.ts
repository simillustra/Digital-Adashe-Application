import { defineConfig, devices } from '@playwright/test';

/**
 * End-to-end smoke tests against a REAL backend (no mocks).
 *   1. backend:   composer serve   (fresh dev database + one SUPER_ADMIN — see README "E2E")
 *   2. console:   npm start        (http://localhost:4200, proxies /api to :8080)
 *   3. tests:     E2E_SUPER_EMAIL=… E2E_SUPER_PASSWORD=… npm run e2e
 * Screenshots land in e2e-artifacts/ (evidence for the Phase 6 gate).
 */
export default defineConfig({
  testDir: './e2e',
  outputDir: './e2e-artifacts/test-output',
  globalSetup: './e2e/global-setup.ts',
  fullyParallel: false,
  workers: 1,
  retries: 0,
  timeout: 60_000,
  expect: { timeout: 10_000 },
  reporter: [['list'], ['html', { outputFolder: 'e2e-artifacts/report', open: 'never' }], ['json', { outputFile: 'e2e-artifacts/results.json' }]],
  use: {
    baseURL: process.env['E2E_BASE_URL'] ?? 'http://localhost:4200',
    trace: 'retain-on-failure',
    screenshot: 'only-on-failure',
  },
  projects: [
    { name: 'desktop', use: { ...devices['Desktop Chrome'], viewport: { width: 1366, height: 900 } }, testIgnore: /mobile\.spec/ },
    { name: 'mobile-375', use: { ...devices['iPhone 13 mini'], browserName: 'chromium', viewport: { width: 375, height: 812 } }, testMatch: /mobile\.spec/ },
  ],
});
