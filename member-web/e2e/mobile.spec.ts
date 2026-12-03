import { Page, expect, test } from '@playwright/test';
import { state } from './support/api';
import { login, shot } from './support/ui';

/** Responsive addendum §8 — must-pass mobile scenarios at 375 px. */
test.describe('375 px', () => {
  test('bottom tab bar (not the sidebar), every destination in one tap, ≥ 44 px targets, inputs ≥ 16 px', async ({ page }) => {
    const { ada } = state();
    await page.goto('/login');
    for (const id of ['login-phone', 'login-password']) {
      expect(parseFloat(await page.getByTestId(id).evaluate(e => getComputedStyle(e).fontSize))).toBeGreaterThanOrEqual(16);
    }
    await shot(page, 'mobile-01-login');
    await login(page, ada);
    const nav = page.getByTestId('bottom-nav');
    await expect(nav).toBeVisible();
    await expect(page.getByRole('navigation', { name: 'Main' }).filter({ has: page.getByTestId('nav-dashboard') })).toBeHidden();
    const box = await nav.boundingBox();
    expect(box!.height).toBeGreaterThanOrEqual(56);
    expect(box!.y + box!.height).toBeCloseTo(812, 0);                           // pinned to the bottom
    expect(await nav.evaluate(e => getComputedStyle(e).paddingBottom)).toBeDefined();
    await expectTouchTargets(page);
    await shot(page, 'mobile-02-dashboard');

    const dest: [string, RegExp][] = [['boards', /\/app\/boards$/], ['wallet', /\/app\/wallet$/], ['payouts', /\/app\/payouts$/],
      ['benefits', /\/app\/benefits$/], ['notifications', /\/app\/notifications$/], ['profile', /\/app\/profile$/], ['dashboard', /\/app\/dashboard$/]];
    for (const [tab, url] of dest) {
      await page.getByTestId(`tab-${tab}`).click();
      await expect(page).toHaveURL(url);
      await expect(page.getByTestId(`tab-${tab}`)).toHaveAttribute('aria-current', 'page');
    }
    await page.getByTestId('tab-payouts').click();
    await expect(page.getByTestId('payout-cards')).toBeVisible();       // cards, not a table, below md
    await expect(page.getByTestId('payout-table')).toBeHidden();
    await shot(page, 'mobile-03-payout-cards');
    await page.getByTestId('tab-profile').click();
    for (const id of ['profile-email', 'profile-nok', 'bank-number']) {
      expect(parseFloat(await page.getByTestId(id).evaluate(e => getComputedStyle(e).fontSize))).toBeGreaterThanOrEqual(16);
    }
  });

  test('tree: horizontal scroll with snap, "You" centred on load, tap → bottom sheet with chips and CTA', async ({ page }) => {
    const { ada, referrals } = state();
    await login(page, ada);
    await page.goto(`/app/boards/${ada.bcUuid}?tab=tree`);
    const sc = page.getByTestId('tree-scroller');
    await expect(sc).toBeVisible();
    expect(await sc.evaluate(e => getComputedStyle(e).scrollSnapType)).toBe('x mandatory');
    expect(await sc.evaluate(e => getComputedStyle(e).overflowX)).toBe('auto');
    const h = (await sc.boundingBox())!.height;
    expect(h / 812).toBeGreaterThan(0.5);
    expect(h / 812).toBeLessThan(0.7);                                     // 55–65 vh
    const you = page.getByTestId('seat-you');
    await expect(you).toBeInViewport();
    const yb = (await you.boundingBox())!;
    const sb = (await sc.boundingBox())!;
    expect(yb.x).toBeGreaterThanOrEqual(sb.x - 1);
    expect(yb.x + yb.width).toBeLessThanOrEqual(sb.x + sb.width + 1);
    expect(await you.locator('.app-seat-avatar').evaluate(e => e.getBoundingClientRect().width)).toBeGreaterThanOrEqual(72);
    await shot(page, 'mobile-04-tree');

    // scroll sideways to the next generation and tap a seat → bottom sheet (not a side panel)
    await sc.evaluate(e => e.scrollBy({ left: 400 }));
    await page.locator(`[data-testid="seat"][data-uuid="${referrals[0].bcUuid}"]`).click();
    const sheet = page.getByTestId('seat-sheet');
    await expect(sheet).toHaveAttribute('data-mode', 'bottom');
    await expect(sheet.getByTestId('status-chip')).toHaveCount(2);
    await expect(page.getByTestId('sheet-partners')).toBeVisible();
    await page.waitForTimeout(700);                                       // after the slideInUp entrance
    const sbx = (await sheet.boundingBox())!;
    expect(sbx.y + sbx.height).toBeCloseTo(812, 0);
    await shot(page, 'mobile-05-bottom-sheet');
    await sheet.getByRole('button', { name: 'Close' }).first().click();

    // own seat → "Open full board detail"
    await sc.evaluate(e => e.scrollTo({ left: 0 }));
    await page.getByTestId('seat-you').click();
    await expect(page.getByTestId('sheet-open')).toBeVisible();
  });

  test('SweetAlert2 buttons are full-width and thumb-sized; FAB opens the create dialog', async ({ page }) => {
    const { ada } = state();
    await login(page, ada);
    await page.getByTestId('tab-boards').click();
    await page.getByTestId('create-bc-fab').click();
    const confirm = page.locator('.swal2-confirm');
    await expect(confirm).toBeVisible();
    await page.waitForTimeout(700);                                       // measure after the zoomIn entrance
    const b = (await confirm.boundingBox())!;
    expect(b.height).toBeGreaterThanOrEqual(44);
    expect(b.width).toBeGreaterThan(250);
    await shot(page, 'mobile-06-create-dialog');
    await page.locator('.swal2-cancel').click();
  });
});

async function expectTouchTargets(page: Page): Promise<void> {
  const small = await page.evaluate(() => Array.from(document.querySelectorAll<HTMLElement>('a[href], button, [role="tab"], input, select'))
    .filter(e => e.offsetParent !== null && !e.closest('.visually-hidden') && !e.classList.contains('app-skip'))
    .map(e => ({ e, r: e.getBoundingClientRect() }))
    .filter(({ r }) => r.width > 0 && (r.height < 43.5 || r.width < 43.5))
    .map(({ e, r }) => `${e.tagName}.${e.className} ${e.textContent?.trim().slice(0, 20)} ${Math.round(r.width)}×${Math.round(r.height)}`));
  expect(small).toEqual([]);
}
