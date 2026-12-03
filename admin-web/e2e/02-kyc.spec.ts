import { expect, test } from '@playwright/test';
import { adminGet, adminToken, ctx, state } from './support/api';
import { login, shot, swalConfirm, swalDismissSuccess } from './support/ui';

test.describe('KYC queue (Identity Officer)', () => {
  test('menu shows only the modules of the role', async ({ page }) => {
    const io = state().staff['IDENTITY_OFFICER'];
    await login(page, io.email, io.password);
    await expect(page.getByTestId('nav-identities')).toBeVisible();
    await expect(page.getByTestId('nav-kyc-queue')).toBeVisible();
    for (const hidden of ['nav-dashboard', 'nav-payouts', 'nav-staff', 'nav-audit-log', 'nav-board-contributions']) {
      await expect(page.getByTestId(hidden)).toHaveCount(0);
    }
    await page.goto('/payouts');
    await expect(page.getByTestId('forbidden')).toBeVisible();
  });

  test('approve from the KYC queue → VERIFIED (confirmed by the API)', async ({ page }) => {
    const s = state();
    const io = s.staff['IDENTITY_OFFICER'];
    const target = s.pending[0];
    await login(page, io.email, io.password);
    await page.getByTestId('nav-kyc-queue').click();
    const row = page.getByTestId(`identity-row-${target.uuid}`);
    await expect(row).toBeVisible();
    await shot(page, 'desktop-03-kyc-queue');
    await row.getByTestId('row-approve').click();
    await expect(page.locator('.swal2-title')).toHaveText('Approve KYC?');
    await shot(page, 'desktop-04-kyc-approve-confirm');
    await swalConfirm(page);
    await swalDismissSuccess(page, 'KYC approved');
    await expect(row).toHaveCount(0);   // left the queue

    const api = await ctx();
    const d = (await adminGet(api, await adminToken(api, io.email, io.password), `/api/v1/admin/personal-identities/${target.uuid}`)).data;
    expect(d.KycStatus).toBe('VERIFIED');
    expect(d.RecentNotifications.map((n: { TemplateKey: string }) => n.TemplateKey)).toContain('kyc.verified');
    await api.dispose();
  });

  test('reject needs a reason, then → REJECTED from the detail page', async ({ page }) => {
    const s = state();
    const io = s.staff['IDENTITY_OFFICER'];
    const target = s.pending[1];
    await login(page, io.email, io.password);
    await page.goto(`/identities/${target.uuid}`);
    await expect(page.getByTestId('identity-name')).toHaveText(target.name);
    await page.getByTestId('kyc-reject').click();
    await page.locator('.swal2-confirm').click();
    await expect(page.locator('.swal2-validation-message')).toContainText('A reason is required');
    await swalConfirm(page, 'ID photo unreadable');
    await swalDismissSuccess(page, 'KYC rejected');
    await expect(page.getByTestId('identity-kyc')).toContainText('REJECTED');
    await shot(page, 'desktop-05-identity-rejected');
  });
});
