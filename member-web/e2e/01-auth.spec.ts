import { expect, test } from '@playwright/test';
import { state, uniquePhone } from './support/api';
import { login, shot, swalConfirm, swalOk } from './support/ui';

test.describe('Auth: register, login, forgot / reset password', () => {
  test('register → SweetAlert2 welcome → dashboard with the KYC-pending banner', async ({ page }) => {
    await page.goto('/');
    await shot(page, 'desktop-01-landing');
    await page.getByTestId('landing-join').click();
    await expect(page).toHaveURL(/\/register$/);

    // server validation shows next to the fields (here: password confirmation mismatch)
    await page.getByTestId('reg-name').fill('Ngozi Eze');
    await page.getByTestId('reg-phone').fill(uniquePhone());
    await page.getByTestId('reg-email').fill(`ngozi.${Date.now()}@e2e.test`);
    await page.getByTestId('reg-idnumber').fill(String(10000000000 + Math.floor(Math.random() * 8e10)));
    await page.getByTestId('reg-password').fill('NgoziPass2026!');
    await page.getByTestId('reg-password2').fill('Different2026!');
    await page.getByTestId('reg-submit').click();
    await expect(page.locator('#r-pw2-err')).toContainText('does not match');
    await expect(page.getByTestId('reg-password2')).toHaveClass(/is-invalid/);
    await shot(page, 'desktop-02-register-validation');

    await page.getByTestId('reg-password2').fill('NgoziPass2026!');
    await page.getByTestId('reg-submit').click();
    await expect(page.locator('.swal2-popup')).toContainText('Welcome to Digital Adashe');
    await swalOk(page);
    await expect(page).toHaveURL(/\/app\/dashboard$/);
    await expect(page.getByTestId('greeting')).toHaveText('Hello, Ngozi');
    await expect(page.getByTestId('kyc-banner')).toContainText('verification pending');
  });

  test('wrong password shows the API error; login honours a safe returnUrl; logout asks first', async ({ page }) => {
    const { ada } = state();
    await page.goto('/app/wallet');
    await expect(page).toHaveURL(/\/login\?returnUrl=%2Fapp%2Fwallet/);
    await page.getByTestId('login-phone').fill(ada.phone);
    await page.getByTestId('login-password').fill('not-the-password');
    await page.getByTestId('login-submit').click();
    await expect(page.getByTestId('login-error')).toBeVisible();
    await shot(page, 'desktop-03-login-error');

    await page.getByTestId('login-password').fill(ada.password);
    await page.getByTestId('login-submit').click();
    await expect(page).toHaveURL(/\/app\/wallet$/);

    // the session survives a reload (refresh token in sessionStorage), never in localStorage
    await page.reload();
    await expect(page.getByTestId('wallet-balance')).toBeVisible();
    expect(await page.evaluate(() => localStorage.length)).toBe(0);
    expect(await page.evaluate(() => Object.keys(sessionStorage))).toEqual(['da.member.rt']);

    await page.getByTestId('avatar').click();
    await page.getByTestId('logout').click();
    await expect(page.locator('.swal2-popup')).toContainText('Sign out?');
    await swalConfirm(page);
    await expect(page).toHaveURL(/\/login$/);
    await page.goto('/app/dashboard');
    await expect(page).toHaveURL(/\/login\?returnUrl/);
  });

  test('an external returnUrl is ignored (no open redirect)', async ({ page }) => {
    await login(page, state().ada);
    await page.getByTestId('avatar').click();
    await page.getByTestId('logout').click();
    await swalConfirm(page);
    await page.goto('/login?returnUrl=' + encodeURIComponent('//evil.example.com/x'));
    await page.getByTestId('login-phone').fill(state().ada.phone);
    await page.getByTestId('login-password').fill(state().ada.password);
    await page.getByTestId('login-submit').click();
    await expect(page).toHaveURL(/localhost:4300\/app\/dashboard$/);
  });

  test('forgot password answers the same for any phone; reset needs the emailed token', async ({ page }) => {
    await page.goto('/login');
    await page.getByRole('link', { name: 'Forgot password?' }).click();
    await page.getByTestId('forgot-phone').fill(uniquePhone());          // nobody has this number
    await page.getByTestId('forgot-submit').click();
    await expect(page.getByTestId('forgot-sent')).toContainText('If the account exists, a reset link has been sent.');
    await shot(page, 'desktop-04-forgot-sent');

    await page.goto('/reset-password');
    await expect(page.getByTestId('reset-missing')).toBeVisible();
    await page.goto('/reset-password#token=' + 'x'.repeat(43));
    await expect(page).toHaveURL(/\/reset-password$/);                    // the token leaves the address bar at once
    await page.locator('#n-pw').fill('BrandNewPass2026!');
    await page.locator('#n-pw2').fill('BrandNewPass2026!');
    await page.getByTestId('reset-submit').click();
    await expect(page.getByTestId('reset-error')).toContainText('invalid or has expired');
  });
});
