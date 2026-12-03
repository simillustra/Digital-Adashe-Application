import { randomBytes } from 'node:crypto';
import { APIRequestContext } from '@playwright/test';
import { mkdirSync, writeFileSync } from 'node:fs';
import { dirname } from 'node:path';
import { E2eState, Member, STATE_FILE, Staff, adminToken, ctx, uniquePhone } from './support/api';

/**
 * Builds the scenario through the public API (no SQL):
 *  - staff: IDENTITY_OFFICER, TREASURER, CEO, RISK_MANAGER, invited by the SUPER_ADMIN, temporary password changed;
 *  - 3 members PENDING KYC (for the KYC queue);
 *  - a root member with 3 referrals, all VERIFIED with Board Contributions → the server creates an L2 referral
 *    bonus payout (1250, CALCULATED) for the root — the payout the Treasurer will batch and mark paid.
 */
export default async function globalSetup(): Promise<void> {
  // No credentials in the repo: the Super Admin of the throwaway e2e database comes from the environment.
  const email = process.env['E2E_SUPER_EMAIL'];
  const password = process.env['E2E_SUPER_PASSWORD'];
  if (!email || !password) throw new Error('Set E2E_SUPER_EMAIL and E2E_SUPER_PASSWORD (a Super Admin of a throwaway e2e database). See README.md → End-to-end tests.');
  const api = await ctx();
  const health = await api.get('/api/v1/health');
  if (!health.ok()) throw new Error(`Backend not reachable through ${process.env['E2E_BASE_URL'] ?? 'http://localhost:4200'}: ${health.status()}`);
  const superToken = await adminToken(api, email, password);
  const auth = { Authorization: `Bearer ${superToken}` };
  const run = Date.now().toString(36);

  const staff: Record<string, Staff> = {};
  const names: Record<string, string> = { IDENTITY_OFFICER: 'Ifeoma Identity', TREASURER: 'Tunde Treasurer', CEO: 'Chika CEO', RISK_MANAGER: 'Rasheed Risk' };
  for (const role of Object.keys(names)) {
    const r = await api.post('/api/v1/admin/staff-users', { headers: auth, data: { FullName: names[role], Email: `${role.toLowerCase()}.${run}@e2e.test`, Role: role } });
    if (r.status() !== 201) throw new Error(`invite ${role}: ${r.status()} ${await r.text()}`);
    const s = (await r.json()).data;
    const finalPassword = `E2e-${role}-${randomBytes(9).toString("base64url")}!`; // random per run, kept only in e2e-artifacts/state.json (git-ignored)
    const t = await adminToken(api, s.Email, s.TemporaryPassword);
    const c = await api.post('/api/v1/admin/auth/password', { headers: { Authorization: `Bearer ${t}` },
      data: { CurrentPassword: s.TemporaryPassword, Password: finalPassword, PasswordConfirmation: finalPassword } });
    if (!c.ok()) throw new Error(`change password ${role}: ${c.status()} ${await c.text()}`);
    staff[role] = { email: s.Email, password: finalPassword, role, name: names[role] };
  }

  const pending: Member[] = [];
  for (const n of ['Amaka Pending', 'Bola Pending', 'Chinedu Pending']) {
    pending.push(await register(api, `${n} ${run}`));
  }

  const root = await register(api, `Root Referrer ${run}`);
  await verify(api, auth, root);
  Object.assign(root, await createBc(api, root, null));
  for (const n of ['Ref One', 'Ref Two', 'Ref Three']) {
    const m = await register(api, `${n} ${run}`);
    await verify(api, auth, m);
    await createBc(api, m, root.code!);
  }
  // A second, identical network: its L2 payout stays READY after the Treasurer test, for the bulk-selection test.
  const root2 = await register(api, `Second Root ${run}`);
  await verify(api, auth, root2);
  Object.assign(root2, await createBc(api, root2, null));
  for (const n of ['Ref Four', 'Ref Five', 'Ref Six']) {
    const m = await register(api, `${n} ${run}`);
    await verify(api, auth, m);
    await createBc(api, m, root2.code!);
  }

  const p = await api.get(`/api/v1/admin/payouts?status=CALCULATED&level=L2&per_page=100`, { headers: auth });
  const payout = (await p.json()).data.find((x: { BoardContributionUuid: string }) => x.BoardContributionUuid === root.bcUuid);
  if (!payout) throw new Error('Expected an L2 referral-bonus payout for the root member');

  const s: E2eState = { super: { email, password, role: 'SUPER_ADMIN', name: 'Super' }, staff, pending, root, l2PayoutUuid: payout.Uuid };
  mkdirSync(dirname(STATE_FILE), { recursive: true });
  writeFileSync(STATE_FILE, JSON.stringify(s, null, 2));
  await api.dispose();
}

async function register(api: APIRequestContext, name: string): Promise<Member> {
  const phone = uniquePhone();
  const pw = 'Member-Pass-2026!';
  const r = await api.post('/api/v1/auth/register', { data: { FullName: name, Phone: phone, GovIdType: 'NIN', GovIdNumber: String(Math.floor(1e10 + Math.random() * 8.9e10)),
    Password: pw, PasswordConfirmation: pw, Email: `${phone.slice(1)}@members.e2e.test` } });
  if (r.status() !== 201) throw new Error(`register ${name}: ${r.status()} ${await r.text()}`);
  const d = (await r.json()).data;
  return { uuid: d.PersonalIdentity.Uuid, name, phone, token: d.AccessToken };
}

async function verify(api: APIRequestContext, auth: Record<string, string>, m: Member): Promise<void> {
  const r = await api.patch(`/api/v1/admin/personal-identities/${m.uuid}/kyc`, { headers: auth, data: { KycStatus: 'VERIFIED' } });
  if (!r.ok()) throw new Error(`verify ${m.name}: ${r.status()} ${await r.text()}`);
}

async function createBc(api: APIRequestContext, m: Member, code: string | null): Promise<{ bcUuid: string; code: string }> {
  const r = await api.post('/api/v1/board-contributions', { headers: { Authorization: `Bearer ${m.token}`, 'Idempotency-Key': crypto.randomUUID() },
    data: { PaymentMethod: 'CASH', ...(code ? { ReferralCode: code } : {}) } });
  if (r.status() !== 201) throw new Error(`BC for ${m.name}: ${r.status()} ${await r.text()}`);
  const d = (await r.json()).data;
  return { bcUuid: d.Uuid, code: d.ReferralCode };
}
