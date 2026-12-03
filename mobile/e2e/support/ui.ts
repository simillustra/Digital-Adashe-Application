import { Page, expect } from '@playwright/test';
import { mkdirSync } from 'node:fs';
import { join } from 'node:path';
import type { Member } from './api';

export const SHOTS = join(__dirname, '..', '..', 'e2e-artifacts', 'screenshots');

/** Mark the welcome carousel as seen (it is covered by its own test). */
export async function skipWelcome(page: Page): Promise<void> {
  await page.addInitScript(() => localStorage.setItem('CapacitorStorage.welcomeSeen', '1'));
}

export async function login(page: Page, m: Pick<Member, 'phone' | 'password'>): Promise<void> {
  await skipWelcome(page);
  await page.goto('/login');
  await page.getByTestId('login-phone').fill(m.phone);
  await page.getByTestId('login-password').fill(m.password);
  await page.getByTestId('login-submit').click();
  await expect(page).toHaveURL(/\/tabs\/home/);
}

/** The Ionic page that is currently shown (Ionic keeps previous pages in the DOM, hidden). */
export function active(page: Page) {
  return page.locator('.ion-page:not(.ion-page-hidden)').last();
}

export async function shot(page: Page, name: string): Promise<void> {
  mkdirSync(SHOTS, { recursive: true });
  await page.waitForTimeout(500);
  await page.screenshot({ path: join(SHOTS, `${name}.png`) });
}
