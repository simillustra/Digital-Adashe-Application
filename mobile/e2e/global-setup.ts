import { APIRequestContext } from '@playwright/test';
import { randomBytes, randomUUID } from 'node:crypto';
import { mkdirSync, writeFileSync } from 'node:fs';
import { dirname } from 'node:path';
import { E2eState, Member, STATE_FILE, ctx, uniquePhone } from './support/api';

/**
 * Builds the scenario through the real API (never the database):
 *  - Ada: verified, one BC; 3 members join with her code → she reaches L2 with HasReferred = 1 → the server calculates the
 *    1250 referral bonus; staff batch-run + mark it paid → her wallet shows 1250;
 *  - Bisi: verified, one BC, advanced by staff L2 → L9 (no referral → no L2 bonus) → reinsertion: L9 375000 − 5000 = 370000
 *    credited, a new cycle-2 BC;
 *  - Kemi: registered, KYC still PENDING; Pat: a member whose password the profile test changes;
 *  - one active benefit item.
 * Member passwords are random per run and kept only in e2e-artifacts/state.json (git-ignored).
 */
export default async function globalSetup(): Promise<void> {
  const email = process.env['E2E_SUPER_EMAIL'];
  const password = process.env['E2E_SUPER_PASSWORD'];
  if (!email || !password) throw new Error('Set E2E_SUPER_EMAIL and E2E_SUPER_PASSWORD (a Super Admin of a throwaway e2e database). See README.md → End-to-end tests.');
  const api = await ctx();
  const health = await api.get('/api/v1/health');
  if (!health.ok()) throw new Error(`Backend not reachable through the dev server: ${health.status()}`);
  const login = await api.post('/api/v1/admin/auth/login', { data: { Email: email, Password: password } });
  if (!login.ok()) throw new Error(`Super Admin login failed: ${login.status()} ${await login.text()}`);
  const staff = { Authorization: `Bearer ${(await login.json()).data.AccessToken}` };

  const ada = await register(api, 'Ada Okafor');
  await verify(api, staff, ada);
  Object.assign(ada, await createBc(api, ada, null));
  const referrals: Member[] = [];
  for (const n of ['Chinedu Okeke', 'Bola Adeyemi', 'Emeka Nwosu']) {
    const m = await register(api, n);
    await verify(api, staff, m);
    Object.assign(m, await createBc(api, m, ada.code!));
    referrals.push(m);
  }
  // the server calculated Ada's L2 bonus (1250, HasReferred = 1); staff run the batch and mark it paid
  const payouts = await (await api.get('/api/v1/admin/payouts?level=L2&status=CALCULATED&per_page=100', { headers: staff })).json();
  const l2 = payouts.data.find((p: { BoardContributionUuid: string }) => p.BoardContributionUuid === ada.bcUuid);
  if (!l2) throw new Error('Ada has no L2 payout: ' + JSON.stringify(payouts.data));
  await ok(api.post('/api/v1/admin/payouts/batch-run', { headers: staff, data: { Levels: ['L2'] } }), 'batch-run');
  await ok(api.post(`/api/v1/admin/payouts/${l2.Uuid}/mark-paid`, { headers: staff, data: { PaymentReference: `E2E-P8-${Date.now()}` } }), 'mark-paid');

  const bisi = await register(api, 'Bisi Adewale');
  await verify(api, staff, bisi);
  Object.assign(bisi, await createBc(api, bisi, null));
  for (const level of ['L2', 'L3', 'L4', 'L5', 'L6', 'L7', 'L8', 'L9']) {
    await ok(api.post(`/api/v1/admin/board-contributions/${bisi.bcUuid}/force-advance`, { headers: staff,
      data: { NewLevel: level, Reason: `E2E Phase 8: mobile view of the full ladder (${level})` } }), `force-advance ${level}`);
  }
  const old = await (await api.get(`/api/v1/admin/board-contributions/${bisi.bcUuid}`, { headers: staff })).json();
  const newBcUuid = old.data.Reinsertions?.[0]?.NewBcUuid as string | undefined;
  if (!newBcUuid) throw new Error('No cycle-2 BC after reinsertion: ' + JSON.stringify(old.data.Reinsertions));

  const pending = await register(api, 'Kemi Pending');
  const pwUser = await register(api, 'Pat Password');
  await verify(api, staff, pwUser);

  const item = await ok(api.post('/api/v1/admin/benefits', { headers: staff,
    data: { Name: 'Rice 50 kg bag', Category: 'FOOD', Description: 'Long-grain parboiled rice.', UnitValue: 45000, StockQuantity: 12 } }), 'benefit');
  await ok(api.post('/api/v1/admin/benefits', { headers: staff,
    data: { Name: 'Annual health check-up', Category: 'HEALTH', Description: 'At a partner clinic.', StockQuantity: 30 } }), 'benefit 2');

  const s: E2eState = { ada, referrals, bisi, bisiOldBc: bisi.bcUuid!, bisiNewBc: newBcUuid, pending, pwUser,
    benefitId: (await item.json()).data.Id, l2PayoutUuid: l2.Uuid };
  mkdirSync(dirname(STATE_FILE), { recursive: true });
  writeFileSync(STATE_FILE, JSON.stringify(s, null, 2));
  await api.dispose();
}

async function ok(p: Promise<import('@playwright/test').APIResponse>, what: string) {
  const r = await p;
  if (!r.ok()) throw new Error(`${what}: ${r.status()} ${await r.text()}`);
  return r;
}

async function register(api: APIRequestContext, name: string): Promise<Member> {
  const phone = uniquePhone();
  const password = `Mem-${randomBytes(9).toString('base64url')}!`;
  const r = await ok(api.post('/api/v1/auth/register', { data: {
    FullName: name, Phone: phone, Email: `${name.split(' ')[0].toLowerCase()}.${randomBytes(4).toString('hex')}@e2e.test`, GovIdType: 'NIN',
    GovIdNumber: String(10000000000 + Math.floor(Math.random() * 89999999999)), Password: password, PasswordConfirmation: password } }), `register ${name}`);
  const d = (await r.json()).data;
  return { uuid: d.PersonalIdentity.Uuid, name, phone, password };
}

async function verify(api: APIRequestContext, staff: Record<string, string>, m: Member): Promise<void> {
  await ok(api.patch(`/api/v1/admin/personal-identities/${m.uuid}/kyc`, { headers: staff, data: { KycStatus: 'VERIFIED' } }), `KYC ${m.name}`);
}

async function createBc(api: APIRequestContext, m: Member, code: string | null): Promise<{ bcUuid: string; code: string }> {
  const t = await ok(api.post('/api/v1/auth/login', { data: { Phone: m.phone, Password: m.password } }), `login ${m.name}`);
  const token = (await t.json()).data.AccessToken;
  const r = await ok(api.post('/api/v1/board-contributions', { headers: { Authorization: `Bearer ${token}`, 'Idempotency-Key': randomUUID() },
    data: { PaymentMethod: 'CASH', ...(code ? { ReferralCode: code } : {}) } }), `BC ${m.name}`);
  const d = (await r.json()).data;
  return { bcUuid: d.Uuid, code: d.ReferralCode };
}
