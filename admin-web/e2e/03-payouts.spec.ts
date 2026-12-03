import { expect, test } from '@playwright/test';
import { adminGet, adminToken, ctx, state } from './support/api';
import { login, shot, swalConfirm, swalDismissSuccess } from './support/ui';

test.describe('Payouts (Treasurer)', () => {
  test('CEO can run the batch but never sees mark-paid', async ({ page }) => {
    const ceo = state().staff['CEO'];
    await login(page, ceo.email, ceo.password);
    await page.goto('/payouts');
    await expect(page.getByTestId('batch-run')).toBeVisible();
    await expect(page.getByTestId('mark-paid')).toHaveCount(0);
    await expect(page.getByTestId('select-all')).toHaveCount(0);
  });

  test('batch-run then mark-paid with a reference, each behind a confirm', async ({ page }) => {
    const s = state();
    const tr = s.staff['TREASURER'];
    await login(page, tr.email, tr.password);
    await page.getByTestId('nav-payouts').click();
    await page.getByTestId('pill-CALCULATED').click();
    await expect(page.getByTestId(`payout-row-${s.l2PayoutUuid}`)).toContainText('₦1,250.00');
    await shot(page, 'desktop-06-payouts-calculated');

    await page.getByTestId('batch-run').click();
    await expect(page.locator('.swal2-title')).toHaveText('Run the payout batch?');
    await swalConfirm(page);
    await swalDismissSuccess(page, 'Batch complete');

    await page.getByTestId('pill-READY').click();
    const row = page.getByTestId(`payout-row-${s.l2PayoutUuid}`);
    await expect(row).toContainText('READY');
    await row.getByTestId('mark-paid').click();
    await expect(page.locator('.swal2-title')).toHaveText('Mark payout as paid?');
    await page.locator('.swal2-confirm').click();
    await expect(page.locator('.swal2-validation-message')).toContainText('payment reference is required');
    await shot(page, 'desktop-07-mark-paid-confirm');
    await swalConfirm(page, 'BANK-REF-E2E-0001');
    await swalDismissSuccess(page, 'Payout marked paid');

    await page.getByTestId('pill-PAID').click();
    await expect(page.getByTestId(`payout-row-${s.l2PayoutUuid}`)).toContainText('BANK-REF-E2E-0001');
    await shot(page, 'desktop-08-payouts-paid');

    const api = await ctx();
    const t = await adminToken(api, tr.email, tr.password);
    const p = (await adminGet(api, t, `/api/v1/admin/payouts?status=PAID&level=L2&per_page=100`)).data.find((x: { Uuid: string }) => x.Uuid === s.l2PayoutUuid);
    expect(p.Status).toBe('PAID');
    expect(p.NetAmount).toBe(1250);
    expect(p.PaymentReference).toBe('BANK-REF-E2E-0001');
    await api.dispose();
  });

  test('selecting rows shows the bulk bar; Esc clears it', async ({ page }) => {
    const tr = state().staff['TREASURER'];
    await login(page, tr.email, tr.password);
    await page.goto('/payouts?status=READY');
    await expect(page.getByTestId('payouts-table')).toBeVisible();   // the second network's payout is READY
    await page.getByTestId('select-all').check();
    await expect(page.locator('tr.table-row-selected').first()).toBeVisible();
    await expect(page.getByTestId('bulk-bar')).toContainText('selected');
    await shot(page, 'desktop-11-payouts-bulk-selected');
    await expect(page.getByTestId('bulk-bar')).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(page.getByTestId('bulk-bar')).toHaveCount(0);
    await expect(page.locator('tr.table-row-selected')).toHaveCount(0);
  });
});
