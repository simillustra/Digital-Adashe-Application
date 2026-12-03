import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { AuthService } from '../../core/auth/auth.service';
import { Payouts } from './payouts';

const ROWS = [
  { Uuid: 'p-ready', MemberName: 'Ada', Level: 'L2', BoardName: 'Bronze-2', GrossAmount: 1250, NetAmount: 1250, Status: 'READY', IsReferralBonus: true },
  { Uuid: 'p-calc', MemberName: 'Bola', Level: 'L3', BoardName: 'Bronze-1', GrossAmount: 7500, NetAmount: 7500, Status: 'CALCULATED', IsReferralBonus: false },
  { Uuid: 'p-paid', MemberName: 'Chi', Level: 'L3', BoardName: 'Bronze-1', GrossAmount: 7500, NetAmount: 7500, Status: 'PAID', PaymentReference: 'REF-1' },
];

describe('Payouts page — actions follow permissions and the API status', () => {
  function render(perms: string[]) {
    TestBed.configureTestingModule({ imports: [Payouts], providers: [provideRouter([]), provideHttpClient(), provideHttpClientTesting()] });
    TestBed.inject(AuthService).me.set({ Role: 'X', Permissions: perms } as never);
    const f = TestBed.createComponent(Payouts);
    f.detectChanges();
    TestBed.inject(HttpTestingController).expectOne(r => r.url === '/api/v1/admin/payouts').flush({ data: ROWS, meta: { page: 1, per_page: 20, total: 3, total_pages: 1 } });
    f.detectChanges();
    return Object.assign(f.nativeElement as HTMLElement, { fixture: f });
  }

  it('Treasurer: mark-paid and a checkbox only on the READY row; batch-run shown', () => {
    const el = render(['payout.read', 'payout.batch_run', 'payout.mark_paid']);
    expect(el.querySelectorAll('[data-testid="mark-paid"]').length).toBe(1);
    expect(el.querySelector('[data-testid="payout-row-p-ready"] [data-testid="mark-paid"]')).not.toBeNull();
    expect(el.querySelectorAll('[data-testid="payout-row-p-calc"] input[type=checkbox]').length).toBe(0);
    expect(el.querySelector('[data-testid="batch-run"]')).not.toBeNull();
    expect(el.querySelector('[data-testid="export-csv"]')).toBeNull();
  });

  it('CEO (no payout.mark_paid): no mark-paid, no selection; batch-run shown', () => {
    const el = render(['payout.read', 'payout.batch_run', 'report.finance']);
    expect(el.querySelector('[data-testid="mark-paid"]')).toBeNull();
    expect(el.querySelector('[data-testid="select-all"]')).toBeNull();
    expect(el.querySelector('[data-testid="batch-run"]')).not.toBeNull();
    expect(el.querySelector('[data-testid="export-csv"]')).not.toBeNull();
  });

  it('selecting a READY row marks it selected and shows the bulk bar', () => {
    const el = render(['payout.read', 'payout.mark_paid']);
    expect(el.querySelector('[data-testid="bulk-bar"]')).toBeNull();
    (el.querySelector('[data-testid="payout-row-p-ready"] input[type=checkbox]') as HTMLInputElement).click();
    el.fixture.detectChanges();
    expect(el.querySelector('[data-testid="payout-row-p-ready"]')!.classList).toContain('table-row-selected');
    expect(el.querySelector('[data-testid="bulk-bar"]')!.textContent).toContain('1 selected');
    document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));
    el.fixture.detectChanges();
    expect(el.querySelector('[data-testid="bulk-bar"]')).toBeNull();
  });

  it('shows amounts exactly as the API sent them', () => {
    const el = render(['payout.read']);
    expect(el.querySelector('[data-testid="payout-row-p-ready"]')!.textContent).toContain('₦1,250.00');
    expect(el.querySelector('[data-testid="payout-row-p-calc"]')!.textContent).toContain('₦7,500.00');
  });
});
