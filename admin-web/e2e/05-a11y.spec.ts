import AxeBuilder from '@axe-core/playwright';
import { expect, test } from '@playwright/test';
import { state } from './support/api';
import { login } from './support/ui';

/** WCAG 2.1 AA scan (axe-core) of the main screens — no serious or critical violations. */
test.describe('Accessibility', () => {
  const pages = ['/dashboard', '/identities', '/kyc-queue', '/board-contributions', '/payouts', '/audit-log', '/staff'];

  test('login page', async ({ page }) => {
    await page.goto('/login');
    await expectNoSeriousViolations(page);
  });

  for (const path of pages) {
    test(`${path}`, async ({ page }) => {
      const s = state();
      await login(page, s.super.email, s.super.password);
      await page.goto(path);
      await expect(page.locator('[data-testid="skeleton"]')).toHaveCount(0);
      await expectNoSeriousViolations(page);
    });
  }
});

async function expectNoSeriousViolations(page: import('@playwright/test').Page): Promise<void> {
  const r = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();
  const bad = r.violations.filter(v => v.impact === 'serious' || v.impact === 'critical');
  expect(bad.map(v => `${v.id} (${v.impact}): ${v.nodes.slice(0, 3).map(n => n.target.join(' ')).join(' | ')}`)).toEqual([]);
}
