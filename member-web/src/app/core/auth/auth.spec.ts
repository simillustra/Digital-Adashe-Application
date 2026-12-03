import { HttpClient, provideHttpClient, withInterceptors } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { Router, UrlTree, provideRouter } from '@angular/router';
import { firstValueFrom } from 'rxjs';
import { handled } from '../api/http-context';
import { SwalService } from '../ui/swal.service';
import { authInterceptor } from './auth.interceptor';
import { AuthService } from './auth.service';
import { authGuard, guestGuard } from './guards';

const ME = { Uuid: 'u1', FullName: 'Ada Okafor', Phone: '+2348012345678', Email: null, KycStatus: 'VERIFIED', AccountStatus: 'ACTIVE',
  WalletBalance: 1250, TotalContributed: 5000, TotalPayoutReceived: 1250, BoardContributionCount: 1 };

describe('Member auth: tokens, refresh, interceptor, guards', () => {
  let http: HttpTestingController;
  let auth: AuthService;
  let swalError: jasmine.Spy;

  beforeEach(() => {
    sessionStorage.clear();
    localStorage.clear();
    TestBed.configureTestingModule({ providers: [provideRouter([]), provideHttpClient(withInterceptors([authInterceptor])), provideHttpClientTesting()] });
    http = TestBed.inject(HttpTestingController);
    auth = TestBed.inject(AuthService);
    swalError = spyOn(TestBed.inject(SwalService), 'error').and.resolveTo();
  });
  afterEach(() => http.verify());

  async function login(): Promise<void> {
    const p = auth.login('+2348012345678', 'secret-password');
    const req = http.expectOne('/api/v1/auth/login');
    expect(req.request.headers.has('Authorization')).toBeFalse();
    req.flush({ data: { AccessToken: 'A1', RefreshToken: 'R1', ExpiresIn: 900, PersonalIdentity: {} } });
    await Promise.resolve();
    const me = http.expectOne('/api/v1/auth/me');
    expect(me.request.headers.get('Authorization')).toBe('Bearer A1');
    me.flush({ data: ME });
    await p;
  }

  it('access token in memory, refresh token in sessionStorage, nothing in localStorage', async () => {
    await login();
    expect(auth.isLoggedIn()).toBeTrue();
    expect(auth.firstName()).toBe('Ada');
    expect(sessionStorage.getItem('da.member.rt')).toBe('R1');
    expect(localStorage.length).toBe(0);
    expect(auth.accessToken()).toBe('A1');
  });

  it('401 → one refresh (the refresh token rotates) → the request is retried', async () => {
    await login();
    const r = firstValueFrom(TestBed.inject(HttpClient).get('/api/v1/me/wallet'));
    http.expectOne('/api/v1/me/wallet').flush({}, { status: 401, statusText: 'Unauthorized' });
    const refresh = http.expectOne('/api/v1/auth/refresh');
    expect(refresh.request.body).toEqual({ RefreshToken: 'R1' });
    refresh.flush({ data: { AccessToken: 'A2', RefreshToken: 'R2', ExpiresIn: 900 } });
    const retry = http.expectOne('/api/v1/me/wallet');
    expect(retry.request.headers.get('Authorization')).toBe('Bearer A2');
    retry.flush({ data: {} });
    await r;
    expect(sessionStorage.getItem('da.member.rt')).toBe('R2');
    expect(swalError).not.toHaveBeenCalled();
  });

  it('concurrent 401s share ONE refresh (refresh tokens are single use)', async () => {
    await login();
    const c = TestBed.inject(HttpClient);
    const a = firstValueFrom(c.get('/api/v1/me/wallet'));
    const b = firstValueFrom(c.get('/api/v1/me/payouts'));
    http.expectOne('/api/v1/me/wallet').flush({}, { status: 401, statusText: 'Unauthorized' });
    http.expectOne('/api/v1/me/payouts').flush({}, { status: 401, statusText: 'Unauthorized' });
    http.expectOne('/api/v1/auth/refresh').flush({ data: { AccessToken: 'A2', RefreshToken: 'R2', ExpiresIn: 900 } });
    http.expectOne('/api/v1/me/wallet').flush({ data: {} });
    http.expectOne('/api/v1/me/payouts').flush({ data: [] });
    await Promise.all([a, b]);
  });

  it('a failed refresh ends the session silently and goes to /login (no error dialog for 401)', async () => {
    await login();
    const nav = spyOn(TestBed.inject(Router), 'navigate').and.resolveTo(true);
    const r = firstValueFrom(TestBed.inject(HttpClient).get('/api/v1/me/wallet'));
    http.expectOne('/api/v1/me/wallet').flush({}, { status: 401, statusText: 'Unauthorized' });
    http.expectOne('/api/v1/auth/refresh').flush({ error: { code: 'UNAUTHENTICATED' } }, { status: 401, statusText: 'Unauthorized' });
    await expectAsync(r).toBeRejected();
    expect(auth.isLoggedIn()).toBeFalse();
    expect(sessionStorage.getItem('da.member.rt')).toBeNull();
    expect(nav.calls.mostRecent().args[0]).toEqual(['/login']);
    expect(swalError).not.toHaveBeenCalled();
  });

  it('global SweetAlert2 error (Web PRD §5.2): failed mutations only — not reads, not 422, not when the caller handles it', async () => {
    await login();
    const c = TestBed.inject(HttpClient);
    const fail = (url: string, status: number) => http.expectOne(url).flush({ error: { code: 'X', message: 'Nope' } }, { status, statusText: 'x' });

    const a = firstValueFrom(c.post('/api/v1/me/notifications/1/read', {})); fail('/api/v1/me/notifications/1/read', 500);
    await expectAsync(a).toBeRejected();
    expect(swalError).toHaveBeenCalledTimes(1);

    const b = firstValueFrom(c.get('/api/v1/me/wallet')); fail('/api/v1/me/wallet', 500);
    const d = firstValueFrom(c.patch('/api/v1/me', {})); fail('/api/v1/me', 422);
    const e = firstValueFrom(c.post('/api/v1/me/benefit-claims', {}, { context: handled() })); fail('/api/v1/me/benefit-claims', 403);
    await Promise.allSettled([b, d, e]);
    expect(swalError).toHaveBeenCalledTimes(1);
  });

  it('a late 401 after signing out does not report an expired session', async () => {
    await login();
    const nav = spyOn(TestBed.inject(Router), 'navigate').and.resolveTo(true);
    spyOn(TestBed.inject(Router), 'navigateByUrl').and.resolveTo(true);
    const late = firstValueFrom(TestBed.inject(HttpClient).get('/api/v1/me/notifications'));
    const out = auth.logout();
    http.expectOne('/api/v1/auth/logout').flush(null, { status: 204, statusText: 'No Content' });
    await out;
    http.expectOne('/api/v1/me/notifications').flush({}, { status: 401, statusText: 'Unauthorized' });
    await expectAsync(late).toBeRejected();
    expect(nav).not.toHaveBeenCalled();
  });

  it('restore() resumes a session from the stored refresh token', async () => {
    sessionStorage.setItem('da.member.rt', 'R9');
    const p = auth.restore();
    http.expectOne('/api/v1/auth/refresh').flush({ data: { AccessToken: 'A9', RefreshToken: 'R10', ExpiresIn: 900 } });
    await new Promise(r => setTimeout(r));
    http.expectOne('/api/v1/auth/me').flush({ data: ME });
    await p;
    expect(auth.isLoggedIn()).toBeTrue();
  });

  it('guards: /app/* needs a session (returnUrl kept); signed-in members skip login', async () => {
    const run = (g: typeof authGuard, url: string) => TestBed.runInInjectionContext(() => g({} as never, { url } as never));
    expect((run(authGuard, '/app/wallet') as UrlTree).toString()).toBe('/login?returnUrl=%2Fapp%2Fwallet');
    expect(run(guestGuard, '/login')).toBeTrue();
    await login();
    expect(run(authGuard, '/app/wallet')).toBeTrue();
    expect((run(guestGuard, '/login') as UrlTree).toString()).toBe('/app/dashboard');
  });
});
