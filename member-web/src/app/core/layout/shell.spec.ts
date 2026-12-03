import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { AuthService } from '../auth/auth.service';
import { Shell } from './shell';

describe('Shell: same 7 destinations in the sidebar and the bottom tab bar (Web PRD §3.2)', () => {
  it('renders both navs with the PRD items, the wallet chip and the unread badge from the API', async () => {
    TestBed.configureTestingModule({ imports: [Shell], providers: [provideRouter([]), provideHttpClient(), provideHttpClientTesting()] });
    TestBed.inject(AuthService).me.set({ FullName: 'Ada Okafor', WalletBalance: 1250 } as never);
    const f = TestBed.createComponent(Shell);
    f.detectChanges();
    TestBed.inject(HttpTestingController).match('/api/v1/me/notifications?per_page=1').forEach(r => r.flush({ data: [], meta: { unread: 3 } }));
    await new Promise(r => setTimeout(r));
    f.detectChanges();
    const el = f.nativeElement as HTMLElement;
    const side = Array.from(el.querySelectorAll('.app-sidebar a')).map(a => a.textContent!.replace(/\d+/g, '').trim());
    expect(side).toEqual(['Dashboard', 'My Boards', 'Wallet', 'Payouts', 'Benefits', 'Notifications', 'Profile']);
    const tabs = Array.from(el.querySelectorAll('[data-testid="bottom-nav"] a')).map(a => a.getAttribute('href'));
    expect(tabs).toEqual(['/app/dashboard', '/app/boards', '/app/wallet', '/app/payouts', '/app/benefits', '/app/notifications', '/app/profile']);
    expect(el.querySelector('[data-testid="wallet-chip"]')!.textContent).toContain('₦1,250.00');
    expect(el.querySelector('[data-testid="bell-badge"]')!.textContent!.trim()).toBe('3');
    expect(el.querySelector('[data-testid="avatar"]')!.textContent).toContain('AO');
  });
});
