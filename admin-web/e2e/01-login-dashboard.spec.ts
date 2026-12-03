import { expect, test } from '@playwright/test';
import { adminGet, adminToken, ctx, state } from './support/api';
import { login, shot } from './support/ui';

test.describe('Login + dashboard', () => {
  test('wrong password shows the API error and keeps the user on login', async ({ page }) => {
    await page.goto('/login');
    await page.getByTestId('login-submit').click();
    await expect(page.locator('#email')).toHaveAttribute('aria-invalid', 'true');
    await page.getByTestId('login-email').fill(state().super.email);
    await page.getByTestId('login-password').fill('definitely-wrong-password');
    await page.getByTestId('login-submit').click();
    await expect(page.getByTestId('login-error')).toContainText('Invalid credentials');
    await expect(page).toHaveURL(/\/login/);
    await shot(page, 'desktop-01-login-error');
  });

  test('CEO sees live KPIs equal to GET /admin/dashboard', async ({ page }) => {
    const s = state();
    const ceo = s.staff['CEO'];
    await login(page, ceo.email, ceo.password);
    await expect(page).toHaveURL(/\/dashboard/);
    await expect(page.getByTestId('role-badge')).toHaveText(/CEO/);

    const api = await ctx();
    const d = (await adminGet(api, await adminToken(api, ceo.email, ceo.password), '/api/v1/admin/dashboard')).data;
    const n = (v: number) => new Intl.NumberFormat('en-NG').format(v);
    await expect(page.getByTestId('kpi-total-identities').getByTestId('kpi-value')).toHaveText(n(d.TotalIdentities));
    await expect(page.getByTestId('kpi-verified').getByTestId('kpi-value')).toHaveText(n(d.VerifiedIdentities));
    await expect(page.getByTestId('kpi-active-bcs').getByTestId('kpi-value')).toHaveText(n(d.ActiveBoardContributions));
    await expect(page.getByTestId('kpi-open-incidents').getByTestId('kpi-value')).toHaveText(n(d.OpenIncidents));
    const pending = (await page.getByTestId('kpi-pending-payouts').getByTestId('kpi-value').innerText()).replace(/[^\d.]/g, '');
    expect(Number(pending)).toBe(d.PendingPayouts);
    await expect(page.getByTestId('ar-kyc')).toContainText(String(d.ActionRequired.PendingKyc));
    await expect(page.getByTestId('recent-audit').locator('li')).toHaveCount(Math.min(10, d.RecentAuditEvents.length));
    await shot(page, 'desktop-02-dashboard-ceo');
    await api.dispose();
  });

  test('a session survives a reload, and sign-out ends it', async ({ page }) => {
    const ceo = state().staff['CEO'];
    await login(page, ceo.email, ceo.password);
    await page.reload();
    await expect(page.getByTestId('role-badge')).toBeVisible();
    await page.getByTestId('logout').click();
    await expect(page).toHaveURL(/\/login/);
    await page.goto('/dashboard');
    await expect(page).toHaveURL(/\/login\?returnUrl=%2Fdashboard/);
  });
});
