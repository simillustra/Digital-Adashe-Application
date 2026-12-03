import { expect, test } from '@playwright/test';
import { ctx, memberGet, memberToken, state } from './support/api';
import { login, shot, swalConfirm } from './support/ui';

test.describe('Wallet, payouts, benefits, notifications', () => {
  test('wallet and payouts show the server amounts: L2 referral bonus 1250, credited once', async ({ page }) => {
    const { ada } = state();
    const api = await ctx();
    const w = (await memberGet(api, await memberToken(api, ada), '/api/v1/me/wallet')).data;
    await login(page, ada);
    await page.getByTestId('nav-wallet').click();
    await expect(page.getByTestId('wallet-balance')).toHaveText('₦1,250.00');
    expect(w.Balance).toBe(1250);
    await expect(page.getByTestId('wallet-credited')).toHaveText('₦1,250.00');
    const row = page.getByTestId('tx-table').locator('tbody tr');
    await expect(row).toHaveCount(1);
    await expect(row).toContainText('Payout credit');
    await expect(row).toContainText('+₦1,250.00');
    await shot(page, 'desktop-12-wallet');

    await page.getByTestId('nav-payouts').click();
    const p = page.getByTestId('payout-table').locator('tbody tr');
    await expect(p).toHaveCount(1);
    await expect(p).toContainText('L2');
    await expect(p).toContainText('referral bonus');
    await expect(p).toContainText('₦1,250.00');
    await expect(p.getByTestId('status-chip')).toHaveAttribute('data-status', 'PAID');
    await page.getByTestId('payout-filter-CALCULATED').click();
    await expect(page.getByTestId('empty-state')).toBeVisible();
    await api.dispose();
  });

  test('benefit claim: confirm → API → toast → my claims; a KYC-pending member is told why not', async ({ page }) => {
    const { ada, pending, benefitId } = state();
    await login(page, ada);
    await page.getByTestId('nav-benefits').click();
    const card = page.getByTestId(`benefit-${benefitId}`);
    await expect(card).toContainText('Rice 50 kg bag');
    await expect(card.getByTestId('stock')).toHaveText('12 left');
    await card.getByTestId('claim').click();
    await expect(page.locator('.swal2-popup')).toContainText('Claim Rice 50 kg bag?');
    await shot(page, 'desktop-13-benefit-confirm');
    await swalConfirm(page);
    await expect(page.locator('.swal2-toast')).toContainText('Claim submitted');
    await expect(page.getByTestId('claim-list').locator('li').first()).toContainText('Rice 50 kg bag × 1');
    await expect(page.getByTestId('claim-list').getByTestId('status-chip').first()).toHaveAttribute('data-status', 'SUBMITTED');
    await shot(page, 'desktop-14-benefits');

    await page.getByTestId('avatar').click();
    await page.getByTestId('logout').click();
    await swalConfirm(page);
    await login(page, pending);
    await page.getByTestId('nav-benefits').click();
    await expect(page.getByTestId('benefits-kyc')).toBeVisible();
    await page.getByTestId(`benefit-${benefitId}`).getByTestId('claim').click();
    await swalConfirm(page);
    await expect(page.locator('.swal2-validation-message')).toContainText('KYC verification is required before claiming a benefit.');
  });

  test('notifications: unread highlighted, mark one read, mark all read, the bell badge follows', async ({ page }) => {
    const { referrals } = state();
    const m = referrals[1];
    await login(page, m);
    const badge = page.getByTestId('bell-badge');
    await expect(badge).toBeVisible();
    const before = Number(await badge.textContent());
    await page.getByTestId('bell').click();
    await expect(page).toHaveURL(/\/app\/notifications$/);
    const unread = page.locator('[data-testid^="note-"][data-read="false"]');
    await expect(unread).toHaveCount(before);
    await shot(page, 'desktop-15-notifications');

    await unread.first().getByTestId('mark-read').click();
    await expect(page.locator('[data-testid^="note-"][data-read="false"]')).toHaveCount(before - 1);
    await expect(badge).toHaveText(String(before - 1));
    await page.getByTestId('mark-all').click();
    await expect(page.locator('.swal2-toast')).toContainText('marked read');
    await expect(page.locator('[data-testid^="note-"][data-read="false"]')).toHaveCount(0);
    await expect(page.getByTestId('bell-badge')).toHaveCount(0);
    await expect(page.getByTestId('mark-all')).toBeDisabled();
  });

  test('profile: read-only identity, edit next of kin, bank details with confirmation, change password', async ({ page }) => {
    const { pwUser } = state();
    const api = await ctx();
    await login(page, pwUser);
    await page.getByTestId('nav-profile').click();
    await expect(page.getByTestId('profile-name')).toHaveText('Pat Password');
    await expect(page.getByTestId('profile-kyc')).toHaveAttribute('data-status', 'VERIFIED');
    await expect(page.getByTestId('profile-readonly')).toContainText('NIN ending');

    await page.getByTestId('profile-nok').fill('Uche Password');
    await page.locator('#p-nokp').fill('+2348031112222');
    await page.getByTestId('save-contact').click();
    await expect(page.locator('.swal2-toast')).toContainText('Profile updated');

    await page.getByTestId('bank-name').fill('Access Bank');
    await page.getByTestId('bank-number').fill('0123456789');
    await page.getByTestId('bank-account-name').fill('Pat Password');
    await page.getByTestId('save-bank').click();
    await expect(page.locator('.swal2-popup')).toContainText('Update your bank details?');
    await expect(page.locator('.swal2-popup')).toContainText('0123456789');
    await shot(page, 'desktop-16-bank-confirm');
    await swalConfirm(page);
    await expect(page.locator('.swal2-toast')).toContainText('Bank details updated');
    const prof = (await memberGet(api, await memberToken(api, pwUser), '/api/v1/me')).data;
    expect([prof.NextOfKinName, prof.BankAccountNumber]).toEqual(['Uche Password', '0123456789']);

    await page.getByTestId('pw-current').fill('wrong-password');
    await page.getByTestId('pw-new').fill('PatNewPass2026!');
    await page.getByTestId('pw-confirm').fill('PatNewPass2026!');
    await page.getByTestId('pw-submit').click();
    await expect(page.locator('#pw-cur-err')).toContainText('incorrect');
    await page.getByTestId('pw-current').fill(pwUser.password);
    await page.getByTestId('pw-submit').click();
    await expect(page.locator('.swal2-popup')).toContainText('Password changed');
    await swalConfirm(page);
    expect((await api.post('/api/v1/auth/login', { data: { Phone: pwUser.phone, Password: 'PatNewPass2026!' } })).status()).toBe(200);
    await shot(page, 'desktop-17-profile');
    await api.dispose();
  });
});
