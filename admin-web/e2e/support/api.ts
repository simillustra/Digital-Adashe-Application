import { APIRequestContext, request } from '@playwright/test';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';

/** Direct API helpers for test SET-UP and VERIFICATION only — the scenarios themselves click through the UI. */
export const BASE = process.env['E2E_BASE_URL'] ?? 'http://localhost:4200';
export const STATE_FILE = join(__dirname, '..', '..', 'e2e-artifacts', 'state.json');

export interface Staff { email: string; password: string; role: string; name: string }
export interface Member { uuid: string; name: string; phone: string; token: string; bcUuid?: string; code?: string }
export interface E2eState { super: Staff; staff: Record<string, Staff>; pending: Member[]; root: Member; l2PayoutUuid: string }

export function state(): E2eState {
  return JSON.parse(readFileSync(STATE_FILE, 'utf8'));
}

export async function ctx(): Promise<APIRequestContext> {
  return request.newContext({ baseURL: BASE, extraHTTPHeaders: { Accept: 'application/json' } });
}

export async function adminToken(api: APIRequestContext, email: string, password: string): Promise<string> {
  const r = await api.post('/api/v1/admin/auth/login', { data: { Email: email, Password: password } });
  if (!r.ok()) throw new Error(`admin login ${email}: ${r.status()} ${await r.text()}`);
  return (await r.json()).data.AccessToken;
}

export async function adminGet<T = any>(api: APIRequestContext, token: string, path: string): Promise<T> {
  const r = await api.get(path, { headers: { Authorization: `Bearer ${token}` } });
  if (!r.ok()) throw new Error(`GET ${path}: ${r.status()} ${await r.text()}`);
  return (await r.json()) as T;
}

export function uniquePhone(): string {
  return '+2348' + String(Math.floor(100000000 + Math.random() * 899999999));
}
