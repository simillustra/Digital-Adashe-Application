import { expect, test } from '@playwright/test';
import { ctx, memberGet, memberToken, state } from './support/api';
import { active, login, shot } from './support/ui';

test.describe('Wallet, Benefits, Profile, Notifications', () => {
  test('wallet: balance from API; Payouts segment shows L9 370,000 = 375,000 − 5,000', async ({ page }) => {
    const s = state();
    await login(page, s.bisi);
    await page.getByTestId('tab-wallet').click();
    const w = active(page);
    await expect(w.getByTestId('wallet-balance')).toContainText('370,000');
    await shot(page, '20-wallet');
    await w.getByTestId('seg-payouts').click();
    const l9 = w.locator('[data-testid="payout-list"] li', { hasText: 'L9' });
    await expect(l9).toContainText('370,000');
    await expect(l9).toContainText('375,000');
    await expect(l9).toContainText('5,000');
    await shot(page, '21-wallet-payouts');
  });

  test('benefits: claim → confirm → success toast → appears in my claims (API agrees)', async ({ page }) => {
    const s = state();
    await login(page, s.ada);
    await page.getByTestId('tab-benefits').click();
    const b = active(page);
    await shot(page, '22-benefits');
    await b.getByTestId(`benefit-${s.benefitId}`).getByTestId('claim').click();
    await expect(page.locator('.swal2-title')).toHaveText('Claim Rice 50 kg bag?');
    await page.locator('.swal2-confirm').click();
    await expect(page.locator('.swal2-toast')).toContainText('Claim submitted');
    await expect(b.locator('[data-testid="claim-list"] li', { hasText: 'Rice 50 kg bag' })).toBeVisible();
    const api = await ctx();
    const claims = await memberGet(api, await memberToken(api, s.ada), '/api/v1/me/benefit-claims');
    await api.dispose();
    expect(claims.data.some((c: { ItemName: string }) => c.ItemName === 'Rice 50 kg bag')).toBe(true);
  });

  test('pending KYC member sees the benefits verification notice', async ({ page }) => {
    await login(page, state().pending);
    await page.getByTestId('tab-benefits').click();
    await expect(active(page).getByTestId('benefits-kyc')).toBeVisible();
  });

  test('profile menu, notifications open + mark read', async ({ page }) => {
    const s = state();
    await login(page, s.ada);
    await page.getByTestId('tab-profile').click();
    const p = active(page);
    await expect(p.getByTestId('profile-name')).toHaveText(s.ada.name);
    await expect(p.getByTestId('bio-toggle')).toHaveCount(0);      // browser: no biometrics offered
    await shot(page, '23-profile');
    await p.getByTestId('menu-notifications').click();
    await expect(page).toHaveURL(/\/tabs\/profile\/notifications/);
    const n = active(page);
    await expect(n.locator('[data-testid="notification-list"] li').first()).toBeVisible();
    await shot(page, '24-notifications');
    await n.getByTestId('mark-all').click();
    await expect(page.locator('.swal2-toast')).toContainText('marked read');
  });
});
