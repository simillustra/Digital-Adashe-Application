import { Page, expect } from '@playwright/test';
import { mkdirSync } from 'node:fs';
import { join } from 'node:path';
import type { Member } from './api';

export const SHOTS = join(__dirname, '..', '..', 'e2e-artifacts', 'screenshots');

export async function login(page: Page, m: Pick<Member, 'phone' | 'password'>, returnUrl?: string): Promise<void> {
  await page.goto(returnUrl ? `/login?returnUrl=${encodeURIComponent(returnUrl)}` : '/login');
  await page.getByTestId('login-phone').fill(m.phone);
  await page.getByTestId('login-password').fill(m.password);
  await page.getByTestId('login-submit').click();
  await expect(page).toHaveURL(returnUrl ? new RegExp(returnUrl.replace(/[?]/g, '\\?')) : /\/app\/dashboard/);
}

/** Confirm the open SweetAlert2 dialog. */
export async function swalConfirm(page: Page): Promise<void> {
  await page.locator('.swal2-confirm').click();
}

export async function swalOk(page: Page): Promise<void> {
  await page.locator('.swal2-confirm').click();
  await expect(page.locator('.swal2-popup')).toBeHidden();
}

/** Screenshot for the evidence pack: viewport only while a dialog is open, otherwise the full page. */
export async function shot(page: Page, name: string): Promise<void> {
  mkdirSync(SHOTS, { recursive: true });
  await page.waitForTimeout(450);   // let entrance animations finish
  const dialog = await page.locator('.swal2-popup:not(.swal2-toast), [data-testid="seat-sheet"]').isVisible().catch(() => false);
  // mobile: what the member sees on screen (full-page captures draw the fixed bars mid-page)
  const mobile = (page.viewportSize()?.width ?? 1366) < 992;
  await page.screenshot({ path: join(SHOTS, `${name}.png`), fullPage: !dialog && !mobile });
}
