import { expect, test } from '@playwright/test';
import { state } from './support/api';
import { login, shot, swalConfirm, swalDismissSuccess } from './support/ui';

test.describe('Roles, staff users, audit log', () => {
  test('a role with no Phase 6 module gets the welcome page and no menu', async ({ page }) => {
    const rm = state().staff['RISK_MANAGER'];
    await login(page, rm.email, rm.password);
    await expect(page).toHaveURL(/\/welcome/);
    await expect(page.locator('.da-nav-item')).toHaveCount(0);
    await page.goto('/staff');
    await expect(page.getByTestId('forbidden')).toBeVisible();
  });

  test('Super Admin invites a staff user, who must change the temporary password', async ({ page, browser }) => {
    const s = state();
    await login(page, s.super.email, s.super.password);
    await page.getByTestId('nav-staff').click();
    await page.getByTestId('invite-toggle').click();
    const email = `invited.${Date.now().toString(36)}@e2e.test`;
    await page.getByTestId('invite-name').fill('Ngozi Network');
    await page.getByTestId('invite-email').fill(email);
    await page.getByTestId('invite-role').selectOption('NETWORK_ADMIN');
    await page.getByTestId('invite-submit').click();
    const temp = (await page.getByTestId('temp-password').innerText()).trim();
    expect(temp.length).toBeGreaterThanOrEqual(16);
    await shot(page, 'desktop-09-staff-invited');
    await page.locator('.swal2-confirm').click();
    await expect(page.getByTestId(`staff-row-${email}`)).toContainText('NETWORK_ADMIN');

    const other = await (await browser.newContext()).newPage();
    await other.goto('/login');
    await other.getByTestId('login-email').fill(email);
    await other.getByTestId('login-password').fill(temp);
    await other.getByTestId('login-submit').click();
    await expect(other).toHaveURL(/\/change-password/);
    await other.getByTestId('cp-CurrentPassword').fill(temp);
    await other.getByTestId('cp-Password').fill('Ngozi-Network-2026!');
    await other.getByTestId('cp-PasswordConfirmation').fill('Ngozi-Network-2026!');
    await other.getByTestId('cp-submit').click();
    await swalDismissSuccess(other, 'Password updated');
    await expect(other).toHaveURL(/\/dashboard/);   // NETWORK_ADMIN holds dashboard.read
    await expect(other.getByTestId('nav-board-contributions')).toBeVisible();

    // deactivate → the user's session ends on the next request
    await page.getByTestId(`staff-row-${email}`).getByTestId('staff-deactivate').click();
    await swalConfirm(page);
    await swalDismissSuccess(page, 'Staff user deactivated');
    await other.reload();
    await expect(other).toHaveURL(/\/login/);
  });

  test('audit log filters by action and expands old/new values; CSV export downloads', async ({ page }) => {
    const s = state();
    await login(page, s.super.email, s.super.password);
    await page.getByTestId('nav-audit-log').click();
    await page.getByTestId('audit-action').fill('KYC_VERIFIED');
    await page.getByTestId('audit-actor-type').selectOption('ADMIN');
    await page.getByTestId('audit-apply').click();
    await expect(page).toHaveURL(/action=KYC_VERIFIED/);
    const first = page.getByTestId('audit-table').locator('tbody tr').first();
    await expect(first).toContainText('KYC_VERIFIED');
    await first.getByRole('button').click();
    await expect(page.locator('.da-json').first()).toContainText('KycStatus');
    await shot(page, 'desktop-10-audit-log');
    const [download] = await Promise.all([page.waitForEvent('download'), page.getByTestId('audit-export').click()]);
    expect(download.suggestedFilename()).toMatch(/^adashe-audit-log-.*\.csv$/);
  });
});
