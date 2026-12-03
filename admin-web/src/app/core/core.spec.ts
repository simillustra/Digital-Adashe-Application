import { HttpErrorResponse, HttpParams } from '@angular/common/http';
import { TestBed } from '@angular/core/testing';
import type { Permission } from './api/types';
import { toParams } from './api/admin-api';
import { homeRoute, visibleNav } from './nav';
import { apiFailure } from './ui/api-error';
import { NairaPipe } from './ui/pipes';
import { StatusChip } from './ui/status-chip';

/** Permission sets exactly as GET /admin/auth/me returns them (backend Permissions::MAP). */
const ROLE_PERMS: Record<string, Permission[]> = {
  SUPER_ADMIN: ['dashboard.read', 'identity.read', 'identity.kyc.approve', 'identity.status.write', 'network.read', 'network.force_advance', 'payout.read',
    'payout.batch_run', 'payout.mark_paid', 'report.finance', 'risk.read', 'risk.write', 'report.risk', 'benefit.read', 'benefit.write', 'security.read',
    'security.write', 'report.security', 'staff.read', 'staff.write', 'role.read', 'audit.read', 'settings.read', 'settings.write', 'system.health_queue'],
  CEO: ['dashboard.read', 'identity.read', 'identity.kyc.approve', 'identity.status.write', 'network.read', 'payout.read', 'payout.batch_run', 'report.finance',
    'risk.read', 'risk.write', 'report.risk', 'benefit.read', 'security.read', 'security.write', 'report.security', 'role.read', 'audit.read'],
  NETWORK_ADMIN: ['dashboard.read', 'network.read', 'network.force_advance'],
  IDENTITY_OFFICER: ['identity.read', 'identity.kyc.approve', 'identity.status.write'],
  TREASURER: ['dashboard.read', 'payout.read', 'payout.batch_run', 'payout.mark_paid', 'report.finance'],
  RISK_MANAGER: ['risk.read', 'risk.write', 'report.risk'],
  MEMBER_WELFARE: ['benefit.read', 'benefit.write'],
};

function menu(role: string): string[] {
  const set = new Set(ROLE_PERMS[role]);
  return visibleNav(p => set.has(p)).flatMap(s => s.items.map(i => i.route));
}

describe('Menu hidden by role (deliverable 8)', () => {
  it('shows exactly the modules each role may open', () => {
    expect(menu('SUPER_ADMIN')).toEqual(['/dashboard', '/identities', '/kyc-queue', '/board-contributions', '/payouts', '/staff', '/audit-log']);
    expect(menu('CEO')).toEqual(['/dashboard', '/identities', '/kyc-queue', '/board-contributions', '/payouts', '/audit-log']);
    expect(menu('NETWORK_ADMIN')).toEqual(['/dashboard', '/board-contributions']);
    expect(menu('IDENTITY_OFFICER')).toEqual(['/identities', '/kyc-queue']);
    expect(menu('TREASURER')).toEqual(['/dashboard', '/payouts']);
    expect(menu('RISK_MANAGER')).toEqual([]);
    expect(menu('MEMBER_WELFARE')).toEqual([]);
  });

  it('lands each role on its first module, or the welcome page', () => {
    const home = (r: string) => homeRoute(p => ROLE_PERMS[r].includes(p));
    expect(home('IDENTITY_OFFICER')).toBe('/identities');
    expect(home('TREASURER')).toBe('/dashboard');
    expect(home('RISK_MANAGER')).toBe('/welcome');
  });
});

describe('API helpers', () => {
  it('toParams drops empty values', () => {
    const p: HttpParams = toParams({ a: 'x', b: '', c: undefined, d: null, e: 0, f: false });
    expect(p.keys()).toEqual(['a', 'e', 'f']);
  });

  it('maps a 422 details object to fields (Interaction States §7.3)', () => {
    const f = apiFailure(new HttpErrorResponse({ status: 422, error: { error: { code: 'VALIDATION_ERROR', message: 'Invalid', details: { Reason: ['Reason is required.'] } } } }));
    expect(f.code).toBe('VALIDATION_ERROR');
    expect(f.fields['Reason']).toEqual(['Reason is required.']);
  });

  it('reports a network failure as "Connection lost"', () => {
    const f = apiFailure(new HttpErrorResponse({ status: 0 }));
    expect(f.network).toBeTrue();
    expect(f.message).toContain('Connection lost');
  });

  it('formats money for display only (the server computes it)', () => {
    expect(new NairaPipe().transform(370000)).toBe('₦370,000.00');
    expect(new NairaPipe().transform(1250)).toBe('₦1,250.00');
    expect(new NairaPipe().transform(null)).toBe('—');
  });
});

describe('StatusChip (Interaction States §6)', () => {
  for (const [status, tone] of [['VERIFIED', 'success'], ['PAID', 'success'], ['PENDING', 'warning'], ['READY', 'warning'], ['REJECTED', 'danger'],
    ['SUSPENDED', 'danger'], ['CALCULATED', 'neutral'], ['CLOSED', 'neutral']] as const) {
    it(`${status} → ${tone}, with text and an icon`, () => {
      const f = TestBed.createComponent(StatusChip);
      f.componentRef.setInput('status', status);
      f.detectChanges();
      const el = f.nativeElement.querySelector('.da-chip') as HTMLElement;
      expect(el.classList).toContain(`da-chip-${tone}`);
      expect(el.textContent?.trim()).toBe(status.replace('_', ' '));
      expect(el.querySelector('.mdi')).not.toBeNull();
    });
  }
});
