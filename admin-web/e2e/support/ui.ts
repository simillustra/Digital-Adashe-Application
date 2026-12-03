import { Page, expect } from '@playwright/test';

export async function login(page: Page, email: string, password: string): Promise<void> {
  await page.goto('/login');
  await page.getByTestId('login-email').fill(email);
  await page.getByTestId('login-password').fill(password);
  await page.getByTestId('login-submit').click();
  await expect(page.getByTestId('role-badge')).toBeVisible();
}

/** SweetAlert2: type into its input (if any) and confirm. */
export async function swalConfirm(page: Page, input?: string): Promise<void> {
  const popup = page.locator('.swal2-popup');
  await expect(popup).toBeVisible();
  if (input !== undefined) {
    await popup.locator('.swal2-input:visible, .swal2-textarea:visible').fill(input);
  }
  await popup.locator('.swal2-confirm').click();
}

export async function swalDismissSuccess(page: Page, title: RegExp | string): Promise<void> {
  const popup = page.locator('.swal2-popup');
  await expect(popup.locator('.swal2-title')).toHaveText(title);
  await popup.locator('.swal2-confirm').click();
  await expect(popup).toBeHidden();
}

/** Evidence screenshot; dialogs are captured once their open animation has finished, at viewport size. */
export async function shot(page: Page, name: string): Promise<void> {
  const dialog = await page.locator('.swal2-popup').isVisible();
  if (dialog) {
    await page.waitForTimeout(400);
  }
  await page.screenshot({ path: `e2e-artifacts/screenshots/${name}.png`, fullPage: !dialog });
}
