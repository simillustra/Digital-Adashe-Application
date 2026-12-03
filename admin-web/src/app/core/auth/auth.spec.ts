import { HttpClient, provideHttpClient, withInterceptors } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { Router, UrlTree, provideRouter } from '@angular/router';
import { firstValueFrom } from 'rxjs';
import { authInterceptor } from './auth.interceptor';
import { AuthService } from './auth.service';
import { authGuard, permissionGuard } from './guards';

const ME = { Uuid: 'u1', FullName: 'Tunde Treasurer', Email: 't@x.org', Role: 'TREASURER', MustChangePassword: false,
  Permissions: ['dashboard.read', 'payout.read', 'payout.batch_run', 'payout.mark_paid', 'report.finance'] };

describe('AuthService + interceptor + guards', () => {
  let http: HttpTestingController;
  let auth: AuthService;

  beforeEach(() => {
    sessionStorage.clear();
    TestBed.configureTestingModule({
      providers: [provideRouter([]), provideHttpClient(withInterceptors([authInterceptor])), provideHttpClientTesting()],
    });
    http = TestBed.inject(HttpTestingController);
    auth = TestBed.inject(AuthService);
  });

  afterEach(() => http.verify());

  async function loginAs(me: object = ME): Promise<void> {
    const p = auth.login('t@x.org', 'secret-password');
    http.expectOne('/api/v1/admin/auth/login').flush({ data: { AccessToken: 'A1', RefreshToken: 'R1', ExpiresIn: 900, AdminUser: {} } });
    await Promise.resolve();
    const me$ = http.expectOne('/api/v1/admin/auth/me');
    expect(me$.request.headers.get('Authorization')).toBe('Bearer A1');
    me$.flush({ data: me });
    await p;
  }

  it('login keeps the access token in memory, the refresh token in sessionStorage, and the server permissions', async () => {
    await loginAs();
    expect(auth.isLoggedIn()).toBeTrue();
    expect(sessionStorage.getItem('da.admin.rt')).toBe('R1');
    expect(auth.can('payout.mark_paid')).toBeTrue();
    expect(auth.can('identity.kyc.approve')).toBeFalse();
    expect(localStorage.length).toBe(0);
  });

  it('never sends the bearer token to login/refresh', async () => {
    const p = auth.login('a@b.c', 'pw');
    const req = http.expectOne('/api/v1/admin/auth/login');
    expect(req.request.headers.has('Authorization')).toBeFalse();
    req.flush({ error: { code: 'UNAUTHENTICATED', message: 'Invalid credentials.' } }, { status: 401, statusText: 'Unauthorized' });
    await expectAsync(p).toBeRejected();
  });

  it('on 401 refreshes once (rotating the refresh token) and retries the request', async () => {
    await loginAs();
    const result = firstValueFrom(TestBed.inject(HttpClient).get('/api/v1/admin/payouts'));
    http.expectOne('/api/v1/admin/payouts').flush({}, { status: 401, statusText: 'Unauthorized' });
    const refresh = http.expectOne('/api/v1/admin/auth/refresh');
    expect(refresh.request.body).toEqual({ RefreshToken: 'R1' });
    refresh.flush({ data: { AccessToken: 'A2', RefreshToken: 'R2', ExpiresIn: 900 } });
    const retry = http.expectOne('/api/v1/admin/payouts');
    expect(retry.request.headers.get('Authorization')).toBe('Bearer A2');
    retry.flush({ data: [], meta: {} });
    await result;
    expect(sessionStorage.getItem('da.admin.rt')).toBe('R2');
  });

  it('a failed refresh ends the session and goes to login', async () => {
    await loginAs();
    const nav = spyOn(TestBed.inject(Router), 'navigate').and.resolveTo(true);
    const result = firstValueFrom(TestBed.inject(HttpClient).get('/api/v1/admin/payouts'));
    http.expectOne('/api/v1/admin/payouts').flush({}, { status: 401, statusText: 'Unauthorized' });
    http.expectOne('/api/v1/admin/auth/refresh').flush({ error: { code: 'UNAUTHENTICATED' } }, { status: 401, statusText: 'Unauthorized' });
    await expectAsync(result).toBeRejected();
    expect(auth.isLoggedIn()).toBeFalse();
    expect(sessionStorage.getItem('da.admin.rt')).toBeNull();
    expect(nav.calls.mostRecent().args[0]).toEqual(['/login']);
  });

  it('PASSWORD_CHANGE_REQUIRED sends the user to the change-password screen', async () => {
    await loginAs();
    const nav = spyOn(TestBed.inject(Router), 'navigateByUrl').and.resolveTo(true);
    const result = firstValueFrom(TestBed.inject(HttpClient).get('/api/v1/admin/payouts'));
    http.expectOne('/api/v1/admin/payouts').flush({ error: { code: 'PASSWORD_CHANGE_REQUIRED', message: 'x' } }, { status: 403, statusText: 'Forbidden' });
    await expectAsync(result).toBeRejected();
    expect(nav).toHaveBeenCalledWith('/change-password');
  });

  it('restore() resumes a session from the stored refresh token', async () => {
    sessionStorage.setItem('da.admin.rt', 'R9');
    const p = auth.restore();
    http.expectOne('/api/v1/admin/auth/refresh').flush({ data: { AccessToken: 'A9', RefreshToken: 'R10', ExpiresIn: 900 } });
    await Promise.resolve();
    await Promise.resolve();
    http.expectOne('/api/v1/admin/auth/me').flush({ data: ME });
    await p;
    expect(auth.isLoggedIn()).toBeTrue();
  });

  it('guards: login required, permission required, password change required', async () => {
    const run = (g: typeof authGuard, url = '/payouts') => TestBed.runInInjectionContext(() => g({} as never, { url } as never));
    const loginTree = run(authGuard) as UrlTree;
    expect(loginTree.toString()).toBe('/login?returnUrl=%2Fpayouts');

    await loginAs();
    expect(run(authGuard)).toBeTrue();
    expect(run(permissionGuard('payout.read'))).toBeTrue();
    expect((run(permissionGuard('staff.read')) as UrlTree).toString()).toBe('/forbidden');

    auth.me.set({ ...ME, MustChangePassword: true } as never);
    expect((run(authGuard) as UrlTree).toString()).toBe('/change-password');
    expect(run(authGuard, '/change-password')).toBeTrue();
  });
});
