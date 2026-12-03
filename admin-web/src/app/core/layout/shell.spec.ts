import { TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { provideHttpClient } from '@angular/common/http';
import { provideHttpClientTesting } from '@angular/common/http/testing';
import { AuthService } from '../auth/auth.service';
import { Shell } from './shell';

describe('Shell', () => {
  function render(role: string, perms: string[]) {
    TestBed.configureTestingModule({ imports: [Shell], providers: [provideRouter([]), provideHttpClient(), provideHttpClientTesting()] });
    TestBed.inject(AuthService).me.set({ FullName: 'Test', Role: role, Permissions: perms } as never);
    const f = TestBed.createComponent(Shell);
    f.detectChanges();
    return f;
  }

  it('renders only permitted menu items and the role badge', () => {
    const el = render('IDENTITY_OFFICER', ['identity.read', 'identity.kyc.approve']).nativeElement as HTMLElement;
    const items = Array.from(el.querySelectorAll('.da-nav-item')).map(a => a.getAttribute('data-testid'));
    expect(items).toEqual(['nav-identities', 'nav-kyc-queue']);
    expect(el.querySelector('[data-testid="role-badge"]')!.textContent).toContain('IDENTITY OFFICER');
    expect(el.textContent).not.toContain('Payouts');
  });

  it('opens and closes the off-canvas menu (aria-expanded, Esc)', () => {
    const f = render('CEO', ['dashboard.read']);
    const el = f.nativeElement as HTMLElement;
    const btn = el.querySelector('[data-testid="hamburger"]') as HTMLButtonElement;
    btn.click();
    f.detectChanges();
    expect(btn.getAttribute('aria-expanded')).toBe('true');
    expect(el.querySelector('#da-sidebar')!.classList).toContain('open');
    document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));
    f.detectChanges();
    expect(btn.getAttribute('aria-expanded')).toBe('false');
  });
});
