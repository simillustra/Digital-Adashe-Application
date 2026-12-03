import { expect, test } from '@playwright/test';
import { ctx, memberGet, memberToken, state } from './support/api';
import { login, shot } from './support/ui';

test.describe('Dashboard + My Boards + Board detail (real BC status from the API)', () => {
  test('the Position hero shows the BC status exactly as GET /board-contributions/{uuid}/status', async ({ page }) => {
    const { ada } = state();
    const api = await ctx();
    const token = await memberToken(api, ada);
    const st = (await memberGet(api, token, `/api/v1/board-contributions/${ada.bcUuid}/status`)).data;
    const me = (await memberGet(api, token, '/api/v1/auth/me')).data;

    await login(page, ada);
    const hero = page.getByTestId('position-hero');
    await expect(hero).toHaveAttribute('data-bc', ada.bcUuid!);
    await expect(page.getByTestId('hero-board')).toHaveText(`${st.BoardName} · ${st.CurrentLevel}`);     // Bronze-2 · L2
    await expect(page.getByTestId('hero-contribution')).toHaveAttribute('data-status', st.ContributionStatus);
    await expect(page.getByTestId('hero-reinsertion')).toHaveAttribute('data-status', st.ReinsertionStatus);
    await expect(page.getByTestId('hero-partners')).toHaveText('3');
    await expect(page.getByTestId('stat-wallet').getByTestId('stat-value')).toHaveText('₦1,250.00');
    expect(me.WalletBalance).toBe(1250);
    await expect(page.getByTestId('stat-contributed').getByTestId('stat-value')).toHaveText('₦5,000.00');
    await expect(page.getByTestId('stat-active').getByTestId('stat-value')).toHaveText('1');
    await expect(page.getByTestId('wallet-chip')).toContainText('₦1,250.00');
    await expect(page.getByTestId('kyc-banner')).toHaveCount(0);
    await expect(page.getByTestId('recent-activity').locator('li')).not.toHaveCount(0);
    await shot(page, 'desktop-05-dashboard');
    await api.dispose();
  });

  test('referral code copy shows the "Copied!" toast and puts the code on the clipboard', async ({ page }) => {
    const { ada } = state();
    await login(page, ada);
    await page.getByTestId('nav-boards').click();
    const card = page.getByTestId(`board-${ada.bcUuid}`);
    await expect(card.getByTestId('referral-code')).toHaveText(ada.code!);
    await card.getByTestId('copy-button').click();
    await expect(page.locator('.swal2-toast')).toContainText('Copied!');
    expect(await page.evaluate(() => navigator.clipboard.readText())).toBe(ada.code);
    await shot(page, 'desktop-06-boards-copied');

    // filters: Reinserted → empty state; All → the card again
    await page.getByTestId('filter-reinserted').click();
    await expect(page.getByTestId('empty-state')).toBeVisible();
    await page.getByTestId('filter-all').click();
    await expect(card).toBeVisible();
  });

  test('board detail: tabs, tree highlights "You", seat side panel, history and referrals', async ({ page }) => {
    const { ada, referrals } = state();
    await login(page, ada);
    await page.goto(`/app/boards/${ada.bcUuid}`);
    await expect(page.getByTestId('detail-contribution')).toHaveAttribute('data-status', 'RECEIVED');
    await expect(page.getByTestId('detail-reinsertion')).toHaveAttribute('data-status', 'IN_PROGRESS');
    await expect(page.getByRole('navigation', { name: 'Breadcrumb' })).toContainText('Overview');
    await expect(page.getByTestId('overview-payouts')).toContainText('₦1,250.00');
    await expect(page.getByTestId('overview-payouts').getByTestId('status-chip')).toHaveAttribute('data-status', 'PAID');

    // Tree: the root seat is "you" (gold ring + label), the referrals are not; one open seat is drawn
    await page.getByTestId('tab-tree').click();
    await expect(page).toHaveURL(/tab=tree/);
    const you = page.getByTestId('seat-you');
    await expect(you).toHaveCount(1);
    await expect(you).toHaveAttribute('data-uuid', ada.bcUuid!);
    await expect(you).toContainText('You');
    await expect(page.getByTestId('seat')).toHaveCount(3);
    await expect(page.getByTestId('seat-open')).toHaveCount(3);       // depth 2: 4 positions in generation 2, 1 taken
    await shot(page, 'desktop-07-tree');

    // depth selector refetches with ?depth=1
    const req = page.waitForRequest(r => r.url().includes('/tree?depth=1'));
    await page.getByTestId('depth-1').click();
    await req;
    await expect(page.getByTestId('seat')).toHaveCount(2);
    await page.getByTestId('depth-2').click();

    // another member's seat → side panel with its status, no link to a board that isn't yours
    await page.locator(`[data-testid="seat"][data-uuid="${referrals[0].bcUuid}"]`).click();
    const sheet = page.getByTestId('seat-sheet');
    await expect(sheet).toHaveAttribute('data-mode', 'side');
    await expect(page.getByTestId('sheet-name')).toHaveText('Chinedu Okeke');
    await expect(sheet.getByTestId('sheet-open')).toHaveCount(0);
    await shot(page, 'desktop-08-tree-side-panel');
    await page.keyboard.press('Escape');
    await expect(sheet).toBeHidden();

    await page.getByTestId('tab-history').click();
    const events = page.getByTestId('panel-history').locator('li');
    await expect(events).toHaveCount(4);
    await expect(events.nth(1)).toContainText('Advanced L1 → L2');
    await expect(events.nth(3)).toContainText('L2 payout paid');
    await shot(page, 'desktop-09-history');

    await page.getByTestId('tab-referrals').click();
    await expect(page.getByTestId('referral-list').locator('li')).toHaveCount(3);
    await expect(page.getByTestId('referral-bonus')).toContainText('₦1,250.00');
    await expect(page.getByTestId('referral-bonus').getByTestId('status-chip')).toHaveAttribute('data-status', 'PAID');
    await shot(page, 'desktop-10-referrals');

    // keyboard: arrow keys move between tabs
    await page.getByTestId('tab-referrals').focus();
    await page.keyboard.press('ArrowLeft');
    await expect(page.getByTestId('tab-history')).toHaveAttribute('aria-selected', 'true');
  });

  test("another member's board answers 'not found'", async ({ page }) => {
    const { ada, bisi } = state();
    await login(page, ada);
    await page.goto(`/app/boards/${bisi.bcUuid}`);
    await expect(page.getByTestId('empty-state')).toContainText('Board not found');
  });

  test('creating a Board Contribution: PRD confirmation, server errors in the dialog, success dialog, new card', async ({ page }) => {
    const { pwUser, pending } = state();
    // KYC pending: the server refuses (403) and the dialog says why
    await login(page, pending);
    await page.getByTestId('create-bc').click();
    await expect(page.locator('.swal2-popup')).toContainText('This requires a new ₦5,000 contribution.');
    await page.getByTestId('bc-method').selectOption('CASH');
    await page.locator('.swal2-confirm').click();
    await expect(page.locator('.swal2-validation-message')).toContainText('KYC verification is required');
    await page.locator('.swal2-cancel').click();

    // verified member: bank transfer without a reference → field error; then success
    await page.getByTestId('avatar').click();
    await page.getByTestId('logout').click();
    await page.locator('.swal2-confirm').click();
    await login(page, pwUser);
    await page.getByTestId('nav-boards').click();
    await expect(page.getByTestId('empty-state')).toBeVisible();
    await page.getByTestId('create-bc').click();
    await page.getByTestId('bc-method').selectOption('BANK_TRANSFER');
    await page.locator('.swal2-confirm').click();
    await expect(page.locator('.swal2-validation-message')).toBeVisible();
    await expect(page.getByTestId('bc-reference')).toHaveClass(/is-invalid/);
    await shot(page, 'desktop-11-create-bc-error');
    await page.getByTestId('bc-reference').fill(`TRX-E2E-${Date.now()}`);
    await page.locator('.swal2-confirm').click();
    await expect(page.locator('.swal2-popup')).toContainText('Board Contribution Created');
    await expect(page.locator('.swal2-popup')).toContainText('Your new position is now active at Bronze-3.');
    await page.locator('.swal2-confirm').click();
    await expect(page.getByTestId('board-list').locator('article')).toHaveCount(1);
  });
});
