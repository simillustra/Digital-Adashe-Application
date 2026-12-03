import { expect, test } from '@playwright/test';
import { state } from './support/api';
import { login, shot } from './support/ui';

/** The L9 rule as the member sees it: gross 375000 − reinsertion fee 5000 → 370000 credited, a new cycle-2 board. */
test('L9 reinsertion: 370000 in the wallet, Completed and reinserted, the new cycle is the hero', async ({ page }) => {
  const { bisi, bisiOldBc, bisiNewBc } = state();
  await login(page, bisi);
  await expect(page.getByTestId('position-hero')).toHaveAttribute('data-bc', bisiNewBc);   // the ACTIVE cycle-2 board
  await expect(page.getByTestId('hero-board')).toHaveText('Bronze-3 · L1');
  await expect(page.getByTestId('stat-wallet').getByTestId('stat-value')).toHaveText('₦370,000.00');
  await shot(page, 'desktop-18-dashboard-after-reinsertion');

  await page.getByTestId('nav-payouts').click();
  const l9 = page.getByTestId('payout-table').locator('tbody tr').filter({ hasText: 'L9' });
  await expect(l9).toContainText('₦375,000.00');
  await expect(l9).toContainText('₦5,000.00');
  await expect(l9).toContainText('₦370,000.00');
  await expect(l9.getByTestId('status-chip')).toHaveAttribute('data-status', 'PAID');
  await expect(page.getByTestId('payout-table').locator('tbody tr')).toHaveCount(7);   // L3–L9 (no referral → no L2 bonus)
  await expect(page.getByTestId('payout-table')).not.toContainText('referral bonus');
  await shot(page, 'desktop-19-payouts-ladder');

  await page.goto(`/app/boards/${bisiOldBc}?tab=history`);
  await expect(page.getByTestId('detail-reinsertion')).toHaveAttribute('data-status', 'COMPLETED_AND_REINSERTED');
  const last = page.getByTestId('panel-history').locator('li').last();
  await expect(last).toContainText('Completed and reinserted');
  await expect(page.getByTestId('panel-history')).toContainText('gross ₦375,000.00 − reinsertion fee ₦5,000.00');
  await shot(page, 'desktop-20-history-reinsertion');
  await last.getByRole('link', { name: 'Open the new cycle' }).click();
  await expect(page).toHaveURL(new RegExp(bisiNewBc));
});
