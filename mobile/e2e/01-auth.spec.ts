import { expect, test } from '@playwright/test';
import { randomBytes } from 'node:crypto';
import { state, uniquePhone } from './support/api';
import { active, login, shot, skipWelcome } from './support/ui';

test.describe('Start, login, register, logout', () => {
  test('first launch shows the 3-screen welcome; Skip goes to login and is remembered', async ({ page }) => {
    await page.goto('/');
    await expect(page).toHaveURL(/\/welcome/);
    await expect(page.locator('.app-welcome-slide h1')).toHaveText(['Contribute', 'Progress', 'Payout & reinsert']);
    await shot(page, '01-welcome');
    await page.getByTestId('welcome-skip').click();
    await expect(page).toHaveURL(/\/login/);
    await page.goto('/');
    await expect(page).toHaveURL(/\/login/);
  });

  test('wrong password: server error in place, stays on login', async ({ page }) => {
    const s = state();
    await skipWelcome(page);
    await page.goto('/login');
    await page.getByTestId('login-phone').fill(s.ada.phone);
    await page.getByTestId('login-password').fill('not-the-password');
    await page.getByTestId('login-submit').click();
    await expect(page.getByTestId('login-error')).toBeVisible();
    await expect(page).toHaveURL(/\/login/);
    await shot(page, '02-login-error');
  });

  test('register → Home with live data; tokens only in session storage (refresh) and memory (access)', async ({ page }) => {
    await skipWelcome(page);
    await page.goto('/register');
    const pw = `Mob-${randomBytes(6).toString('hex')}!`;
    await page.getByTestId('reg-FullName').fill('Ngozi Mobile');
    await page.getByTestId('reg-Phone').fill(uniquePhone());
    await page.getByTestId('reg-GovIdNumber').fill(String(10000000000 + Math.floor(Math.random() * 89999999999)));
    await page.getByTestId('reg-Password').fill(pw);
    await page.getByTestId('reg-PasswordConfirmation').fill(pw);
    await shot(page, '03-register');
    await page.getByTestId('reg-submit').click();
    await expect(page).toHaveURL(/\/tabs\/home/);
    await expect(active(page).getByTestId('greeting')).toHaveText('Hello, Ngozi');
    await expect(active(page).getByTestId('kyc-banner')).toBeVisible();
    const storage = await page.evaluate(() => ({ local: JSON.stringify(localStorage), session: Object.keys(sessionStorage) }));
    expect(storage.local).not.toMatch(/eyJ|refresh/i);      // nothing token-like in localStorage
    expect(storage.session).toContain('da.mobile.refreshToken');
    await shot(page, '04-home-new-member');
  });

  test('logout (confirm) clears stored session and returns to login', async ({ page }) => {
    await login(page, state().ada);
    await page.getByTestId('tab-profile').click();
    await active(page).getByTestId('logout').click();
    await expect(page.locator('.swal2-title')).toHaveText('Sign out?');
    await shot(page, '05-logout-confirm');
    await page.locator('.swal2-confirm').click();
    await expect(page).toHaveURL(/\/login/);
    const keys = await page.evaluate(() => Object.keys(sessionStorage).filter(k => k.startsWith('da.mobile.')));
    expect(keys).toEqual([]);
    await page.goto('/tabs/home');
    await expect(page).toHaveURL(/\/login/);
  });
});
