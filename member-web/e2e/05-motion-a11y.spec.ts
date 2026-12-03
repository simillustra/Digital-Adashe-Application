import AxeBuilder from '@axe-core/playwright';
import { Page, expect, test } from '@playwright/test';
import { state } from './support/api';
import { login } from './support/ui';

/** Records every animate.css class ever added to the page (MutationObserver installed before the app starts). */
async function recordAnimations(page: Page): Promise<void> {
  await page.addInitScript(() => {
    (window as unknown as { __anim: string[] }).__anim = [];
    new MutationObserver(list => {
      for (const m of list) {
        const el = m.target as Element;
        if (m.type === 'attributes' && el.className && typeof el.className === 'string' && el.className.includes('animate__')) {
          (window as unknown as { __anim: string[] }).__anim.push(el.className);
        }
      }
    }).observe(document, { subtree: true, attributes: true, attributeFilter: ['class'] });
  });
}
const seen = (page: Page) => page.evaluate(() => (window as unknown as { __anim: string[] }).__anim);

async function tour(page: Page): Promise<void> {
  const { ada } = state();
  await login(page, ada);
  await expect(page.getByTestId('position-hero')).toBeVisible();
  await page.getByTestId('nav-boards').click();
  await page.getByTestId(`board-${ada.bcUuid}`).getByTestId('copy-button').click();
  await expect(page.locator('.swal2-toast')).toBeVisible();
  await page.goto(`/app/boards/${ada.bcUuid}?tab=tree`);
  await expect(page.getByTestId('seat-you')).toBeVisible();
  await page.getByTestId('seat').first().click();
  await expect(page.getByTestId('seat-sheet')).toBeVisible();
  await page.waitForTimeout(600);
}

test.describe('Motion (Web PRD §4.2, §11)', () => {
  test('prefers-reduced-motion: reduce → no animate.css class is ever applied', async ({ browser }) => {
    const context = await browser.newContext({ reducedMotion: 'reduce', viewport: { width: 1366, height: 900 }, permissions: ['clipboard-read', 'clipboard-write'] });
    const page = await context.newPage();
    await recordAnimations(page);
    await tour(page);
    expect(await seen(page)).toEqual([]);
    expect(await page.locator('[class*="animate__"]').count()).toBe(0);
    await context.close();
  });

  test('motion allowed → entrance, toast/popup and the "You" pulse animations run', async ({ browser }) => {
    const context = await browser.newContext({ reducedMotion: 'no-preference', viewport: { width: 1366, height: 900 }, permissions: ['clipboard-read', 'clipboard-write'] });
    const page = await context.newPage();
    await recordAnimations(page);
    await tour(page);
    const classes = (await seen(page)).join(' ');
    expect(classes).toContain('animate__fadeInUp');
    expect(classes).toContain('animate__pulse');
    await context.close();
  });
});

test.describe('Accessibility (axe-core, WCAG 2.1 AA)', () => {
  test.use({ reducedMotion: 'reduce' });   // measure the settled page, not a frame of an entrance animation
  for (const path of ['/', '/login', '/register']) {
    test(`public ${path}`, async ({ page }) => {
      await page.goto(path);
      await expectNoSerious(page);
    });
  }
  for (const path of ['/app/dashboard', '/app/boards', 'board', '/app/wallet', '/app/payouts', '/app/benefits', '/app/notifications', '/app/profile']) {
    test(`member ${path}`, async ({ page }) => {
      const { ada } = state();
      await login(page, ada);
      await page.goto(path === 'board' ? `/app/boards/${ada.bcUuid}?tab=tree` : path);
      await expect(page.getByTestId('skeleton')).toHaveCount(0);
      await page.waitForTimeout(500);
      await expectNoSerious(page);
    });
  }
});

async function expectNoSerious(page: Page): Promise<void> {
  const r = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();
  const bad = r.violations.filter(v => v.impact === 'serious' || v.impact === 'critical');
  expect(bad.map(v => `${v.id} (${v.impact}): ${v.nodes.slice(0, 3).map(n => n.target.join(' ')).join(' | ')}`)).toEqual([]);
}
