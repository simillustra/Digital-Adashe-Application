import { expect, test } from '@playwright/test';
import { ctx, memberGet, memberToken, state } from './support/api';
import { active, login, shot } from './support/ui';

test.describe('Home, Boards, Create BC, tree', () => {
  test('Home shows the live position hero and stats from the API', async ({ page }) => {
    const s = state();
    const api = await ctx();
    const token = await memberToken(api, s.ada);
    const me = (await memberGet(api, token, '/api/v1/auth/me')).data;
    const bc = (await memberGet(api, token, `/api/v1/board-contributions/${s.ada.bcUuid}`)).data;
    await api.dispose();

    await login(page, s.ada);
    const home = active(page);
    await expect(home.getByTestId('position-hero')).toHaveAttribute('data-bc', s.ada.bcUuid!);
    await expect(home.getByTestId('hero-board')).toHaveText(`${bc.BoardName} · ${bc.CurrentLevel}`);
    await expect(home.getByTestId('hero-partners')).toHaveText(String(bc.TotalPartnersUnder));
    await expect(home.getByTestId('stat-wallet')).toContainText('1,250');
    expect(Number(me.WalletBalance)).toBe(1250);
    const box = await home.locator('.app-hero app-level-badge .app-badge').boundingBox();
    expect(box!.width).toBeGreaterThanOrEqual(88);          // Mobile PRD §5.2 hero badge ≥ 88 px
    await shot(page, '10-home');
  });

  test('FAB → PRD confirm → payment form → BC created end-to-end (haptic/toast), list and API agree', async ({ page }) => {
    const s = state();
    await login(page, s.pwUser);
    await page.getByTestId('tab-boards').click();
    const boards = active(page);
    await expect(boards.getByTestId('empty-state')).toBeVisible();
    await boards.getByTestId('fab-create').click();
    await expect(page.locator('.swal2-title')).toHaveText('Create Board Contribution?');
    await expect(page.locator('.swal2-html-container')).toContainText('This requires a ₦5,000 contribution.');
    await shot(page, '11-create-confirm');
    await page.locator('.swal2-confirm').click();
    await expect(page.locator('.swal2-title')).toHaveText('Payment details');
    await page.getByTestId('bc-reference').fill(`E2E-MOB-${Date.now()}`);
    await page.getByTestId('bc-referral').fill(s.ada.code!);
    await shot(page, '12-create-form');
    await page.locator('.swal2-confirm').click();
    await expect(page.locator('.swal2-toast')).toContainText('Board Contribution created');
    await expect(boards.locator('[data-testid="board-list"] > li')).toHaveCount(1);
    await shot(page, '13-boards-after-create');

    const api = await ctx();
    const list = await memberGet(api, await memberToken(api, s.pwUser), '/api/v1/me/board-contributions');
    await api.dispose();
    expect(list.meta.total).toBe(1);
    expect(list.data[0].ContributionStatus).toBeDefined();
  });

  test('board card copy → clipboard + toast', async ({ page }) => {
    const s = state();
    await login(page, s.ada);
    await page.getByTestId('tab-boards').click();
    const card = active(page).getByTestId(`board-${s.ada.bcUuid}`);
    await card.getByTestId('copy').click();
    await expect(page.locator('.swal2-toast')).toContainText('Copied');
    expect(await page.evaluate(() => navigator.clipboard.readText())).toBe(s.ada.code);
  });

  test('board detail: tree snaps by generation, "You" highlighted, seat tap opens the bottom sheet', async ({ page }) => {
    const s = state();
    await login(page, s.ada);
    await active(page).getByTestId('view-tree').click();
    await expect(page).toHaveURL(new RegExp(`/tabs/boards/${s.ada.bcUuid}`));
    const d = active(page);
    await expect(d.getByTestId('panel-tree')).toBeVisible();
    const you = d.getByTestId('seat-you');
    await expect(you).toBeVisible();
    const scroller = d.getByTestId('tree-scroller');
    expect(await scroller.evaluate(e => getComputedStyle(e).scrollSnapType)).toContain('x');
    const size = await you.locator('.app-seat-avatar').boundingBox();
    expect(size!.width).toBeGreaterThanOrEqual(72);
    await shot(page, '14-tree');
    await d.locator('[data-testid="seat"]').first().click();
    const sheet = page.getByTestId('seat-sheet');
    await expect(sheet).toBeVisible();
    await expect(sheet.getByTestId('sheet-open')).toHaveCount(0);   // someone else's seat: summary only
    await shot(page, '15-seat-sheet');
  });

  test('board detail segments: history and referrals (L2 bonus 1250 only because HasReferred)', async ({ page }) => {
    const s = state();
    await login(page, s.ada);
    await page.goto(`/tabs/boards/${s.ada.bcUuid}`);
    const d = active(page);
    await d.getByTestId('seg-history').click();
    await expect(d.locator('[data-event="CREATED"]')).toBeVisible();
    await d.getByTestId('seg-referrals').click();
    await expect(d.getByTestId('referral-bonus')).toContainText('1,250');
    const api = await ctx();
    const refs = await memberGet(api, await memberToken(api, s.ada), `/api/v1/board-contributions/${s.ada.bcUuid}/referrals`);
    await api.dispose();
    expect(refs.data.length).toBeGreaterThanOrEqual(3);           // 3 from setup (+ the member the Create BC test referred)
    await expect(d.locator('[data-testid="referral-list"] > li')).toHaveCount(refs.data.length);
    await shot(page, '16-referrals');
  });
});
