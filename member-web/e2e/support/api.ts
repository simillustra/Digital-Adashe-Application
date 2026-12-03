import { APIRequestContext, request } from '@playwright/test';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';

/** API helpers for test SET-UP and VERIFICATION only — the scenarios click through the UI. */
export const BASE = process.env['E2E_BASE_URL'] ?? 'http://localhost:4300';
export const STATE_FILE = join(__dirname, '..', '..', 'e2e-artifacts', 'state.json');

export interface Member { uuid: string; name: string; phone: string; password: string; bcUuid?: string; code?: string }
export interface E2eState {
  ada: Member; referrals: Member[]; bisi: Member; bisiOldBc: string; bisiNewBc: string; pending: Member; pwUser: Member;
  benefitId: number; l2PayoutUuid: string;
}

export function state(): E2eState {
  return JSON.parse(readFileSync(STATE_FILE, 'utf8'));
}

export async function ctx(): Promise<APIRequestContext> {
  return request.newContext({ baseURL: BASE, extraHTTPHeaders: { Accept: 'application/json' } });
}

export function uniquePhone(): string {
  return '+2348' + String(Math.floor(100000000 + Math.random() * 899999999));
}

/** Member access token (for verification calls only). */
export async function memberToken(api: APIRequestContext, m: Pick<Member, 'phone' | 'password'>): Promise<string> {
  const r = await api.post('/api/v1/auth/login', { data: { Phone: m.phone, Password: m.password } });
  if (!r.ok()) throw new Error(`member login ${m.phone}: ${r.status()} ${await r.text()}`);
  return (await r.json()).data.AccessToken;
}

export async function memberGet<T = any>(api: APIRequestContext, token: string, path: string): Promise<T> {
  const r = await api.get(path, { headers: { Authorization: `Bearer ${token}` } });
  if (!r.ok()) throw new Error(`GET ${path}: ${r.status()} ${await r.text()}`);
  return (await r.json()) as T;
}
