import { expect, test } from '@playwright/test';
import { state } from './support/api';
import { active, login, shot } from './support/ui';

test.describe('Offline (Mobile PRD §4.4)', () => {
  test('connection drops: banner shows and Create BC is blocked with a clear message — nothing sent', async ({ page, context }) => {
    await login(page, state().ada);
    await expect(active(page).getByTestId('position-hero')).toBeVisible();
    let posted = false;
    page.on('request', r => { if (r.method() === 'POST' && r.url().includes('/board-contributions')) posted = true; });
    await context.setOffline(true);
    await expect(active(page).getByTestId('offline-banner')).toBeVisible();
    await page.getByTestId('tab-boards').click();
    await active(page).getByTestId('fab-create').click();
    await expect(page.locator('.swal2-title')).toHaveText('You are offline');
    await expect(page.locator('.swal2-html-container')).toContainText('Nothing was sent');
    await shot(page, '30-offline-blocked');
    expect(posted).toBe(false);
    await page.locator('.swal2-confirm').click();
    await context.setOffline(false);
    await expect(active(page).getByTestId('offline-banner')).toHaveCount(0);
  });

  test('app restarts with the server unreachable: cached dashboard, read-only, offline banner', async ({ page }) => {
    const s = state();
    await login(page, s.ada);
    await expect(active(page).getByTestId('hero-board')).toBeVisible();
    const board = await active(page).getByTestId('hero-board').textContent();
    await page.waitForTimeout(500);                         // cache write
    await page.route('**/api/**', r => r.abort('internetdisconnected'));
    await page.reload();
    await expect(page).toHaveURL(/\/tabs\/home/);
    const home = active(page);
    await expect(home.getByTestId('offline-banner')).toBeVisible();
    await expect(home.getByTestId('hero-board')).toHaveText(board!);
    await expect(home.getByTestId('stat-wallet')).toContainText('1,250');
    await shot(page, '31-offline-cached-home');
  });
});
