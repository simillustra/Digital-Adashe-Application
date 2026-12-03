import { Page, expect, test } from '@playwright/test';
import { state } from './support/api';
import { login, shot, swalConfirm, swalDismissSuccess } from './support/ui';

/** Admin Web PRD §12 at 375 px: off-canvas sidebar, tables become cards, large touch targets, KYC still usable. */
test.describe('375 px', () => {
  test('off-canvas navigation, cards instead of tables, touch targets ≥ 44 px', async ({ page }) => {
    const s = state();
    await login(page, s.super.email, s.super.password);
    await expect(page.getByTestId('sidebar')).not.toBeInViewport();
    await shot(page, 'mobile-01-dashboard');
    await page.getByTestId('hamburger').click();
    await expect(page.getByTestId('sidebar')).toBeInViewport();
    await shot(page, 'mobile-02-offcanvas');
    await page.keyboard.press('Escape');
    await expect(page.getByTestId('sidebar')).not.toBeInViewport();
    await expect(page.getByTestId('hamburger')).toBeFocused();

    await page.getByTestId('hamburger').click();
    await page.getByTestId('nav-payouts').click();
    await expect(page.getByTestId('sidebar')).not.toBeInViewport();
    await expect(page.getByTestId('payouts-table')).toBeHidden();
    await expect(page.locator('.da-cards .da-item-card').first()).toBeVisible();
    await shot(page, 'mobile-03-payouts-cards');
    await expectTouchTargets(page);
  });

  test('KYC approve from a card with large buttons', async ({ page }) => {
    const s = state();
    const io = s.staff['IDENTITY_OFFICER'];
    const target = s.pending[2];
    await login(page, io.email, io.password);
    await page.goto(`/identities/${target.uuid}`);
    const bar = page.getByTestId('kyc-decision-bar');
    await expect(bar).toBeInViewport();
    const box = (await page.getByTestId('kyc-approve').boundingBox())!;
    expect(box.height).toBeGreaterThanOrEqual(44);
    await shot(page, 'mobile-04-kyc-detail');
    await page.getByTestId('kyc-approve').click();
    await shot(page, 'mobile-05-kyc-swal');
    await swalConfirm(page);
    await swalDismissSuccess(page, 'KYC approved');
    await expect(page.getByTestId('identity-kyc')).toContainText('VERIFIED');
    await expect(bar).toHaveCount(0);
    await expectTouchTargets(page);
  });
});

/** Every visible button/link/input in the content and top bar is at least 44 px tall (PRD §12.3). */
async function expectTouchTargets(page: Page): Promise<void> {
  const small = await page.evaluate(() => {
    const out: string[] = [];
    for (const el of Array.from(document.querySelectorAll<HTMLElement>('.da-topbar button, .da-topbar a, main button, main a.btn, main input:not([type=checkbox]):not([type=radio]), main select'))) {
      const r = el.getBoundingClientRect();
      if (r.width > 0 && r.height > 0 && r.height < 43.5) out.push(`${el.tagName}.${el.className} ${Math.round(r.height)}px "${el.textContent?.trim().slice(0, 30)}"`);
    }
    return out;
  });
  expect(small, small.join('\n')).toEqual([]);
}
