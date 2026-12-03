import { HttpErrorResponse, HttpRequest, provideHttpClient, withInterceptors, HttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { Router, provideRouter } from '@angular/router';
import { firstValueFrom, of, throwError } from 'rxjs';
import { MemberApi } from '../api/member-api';
import type { Me } from '../api/types';
import { DashboardCache } from '../native/dashboard-cache';
import { NetworkService } from '../native/network.service';
import { IS_NATIVE, NETWORK, SECURE_STORAGE } from '../native/plugins';
import { SecureStore } from '../native/secure-store';
import { SwalService } from '../ui/swal.service';
import { authInterceptor } from './auth.interceptor';
import { AuthService } from './auth.service';

const ME = { Uuid: 'u1', FullName: 'Ada Okafor', KycStatus: 'VERIFIED', BoardContributionCount: 1, WalletBalance: 1250 } as unknown as Me;

describe('AuthService (mobile session)', () => {
  let api: jasmine.SpyObj<MemberApi>;

  beforeEach(() => {
    sessionStorage.clear();
    api = jasmine.createSpyObj('MemberApi', ['login', 'refresh', 'logout', 'authMe']);
    api.login.and.returnValue(of({ AccessToken: 'at-1', RefreshToken: 'rt-1' }) as never);
    api.authMe.and.returnValue(of(ME));
    api.logout.and.returnValue(of(undefined));
    TestBed.configureTestingModule({ providers: [provideRouter([]), { provide: MemberApi, useValue: api },
      { provide: IS_NATIVE, useValue: false }, { provide: SECURE_STORAGE, useValue: {} }] });
    spyOn(TestBed.inject(Router), 'navigateByUrl').and.resolveTo(true);
    spyOn(TestBed.inject(Router), 'navigate').and.resolveTo(true);
  });
  afterEach(() => sessionStorage.clear());

  it('login keeps the access token in memory only; the refresh token goes to secure storage', async () => {
    const auth = TestBed.inject(AuthService);
    await auth.login('+2348000000000', 'pw');
    expect(auth.accessToken()).toBe('at-1');
    expect(await TestBed.inject(SecureStore).get('refreshToken')).toBe('rt-1');
    expect(JSON.stringify(sessionStorage)).not.toContain('at-1');
    expect(JSON.stringify(localStorage)).not.toContain('at-1');
  });

  it('logout calls the API and clears secure storage (tokens, biometric flag, cached dashboard, push token)', async () => {
    const auth = TestBed.inject(AuthService);
    const store = TestBed.inject(SecureStore);
    await auth.login('+2348000000000', 'pw');
    await store.set('biometricEnabled', true);
    await store.set('dashboardCache', { me: ME });
    await store.set('pushToken', 'tok');
    await auth.logout();
    expect(api.logout).toHaveBeenCalled();
    for (const k of ['refreshToken', 'biometricEnabled', 'dashboardCache', 'pushToken'] as const) {
      expect(await store.get(k)).withContext(k).toBeNull();
    }
    expect(auth.isLoggedIn()).toBeFalse();
    expect(auth.accessToken()).toBeNull();
  });

  it('restore with biometric unlock enabled: locked until the check passes (no token refresh before)', async () => {
    const store = TestBed.inject(SecureStore);
    await store.set('refreshToken', 'rt-9');
    await store.set('biometricEnabled', true);
    const auth = TestBed.inject(AuthService);
    await auth.restore();
    expect(auth.locked()).toBeTrue();
    expect(api.refresh).not.toHaveBeenCalled();
  });

  it('restore offline: keeps the session with the cached dashboard (read-only)', async () => {
    api.refresh.and.returnValue(throwError(() => new HttpErrorResponse({ status: 0 })));
    await TestBed.inject(SecureStore).set('refreshToken', 'rt-9');
    await TestBed.inject(DashboardCache).save({ me: ME, boards: [], heroStatus: null, activeCount: 0, recent: [] });
    const auth = TestBed.inject(AuthService);
    await auth.restore();
    expect(auth.offlineSession()).toBeTrue();
    expect(auth.isLoggedIn()).toBeTrue();
    expect(auth.me()?.FullName).toBe('Ada Okafor');
  });

  it('restore with a revoked refresh token: local session wiped', async () => {
    api.refresh.and.returnValue(throwError(() => new HttpErrorResponse({ status: 401 })));
    const store = TestBed.inject(SecureStore);
    await store.set('refreshToken', 'rt-old');
    const auth = TestBed.inject(AuthService);
    await auth.restore();
    expect(auth.isLoggedIn()).toBeFalse();
    expect(await store.get('refreshToken')).toBeNull();
  });
});

describe('authInterceptor', () => {
  let http: HttpClient;
  let ctrl: HttpTestingController;
  let swal: jasmine.SpyObj<SwalService>;
  let net: NetworkService;

  beforeEach(() => {
    swal = jasmine.createSpyObj('swal', ['error', 'toast']);
    TestBed.configureTestingModule({ providers: [provideRouter([]), provideHttpClient(withInterceptors([authInterceptor])), provideHttpClientTesting(),
      { provide: SwalService, useValue: swal }, { provide: IS_NATIVE, useValue: false }, { provide: SECURE_STORAGE, useValue: {} },
      { provide: NETWORK, useValue: { getStatus: async () => ({ connected: true }), addListener: async () => ({}) } }] });
    net = TestBed.inject(NetworkService);
    http = TestBed.inject(HttpClient);
    ctrl = TestBed.inject(HttpTestingController);
  });
  afterEach(() => ctrl.verify());

  it('offline: state-changing requests never leave the device', async () => {
    net.online.set(false);
    const err = await firstValueFrom(http.post('/api/v1/board-contributions', {})).catch(e => e);
    expect(err.status).toBe(0);
    ctrl.expectNone(() => true);
    expect(swal.error).toHaveBeenCalled();
  });

  it('offline: reads still go out (the page falls back to cache itself)', () => {
    net.online.set(false);
    http.get('/api/v1/me/wallet').subscribe({ error: () => undefined });
    ctrl.expectOne('/api/v1/me/wallet').flush({});
  });

  it('adds the bearer token on member calls, never on login', async () => {
    const auth = TestBed.inject(AuthService);
    spyOn(auth, 'accessToken').and.returnValue('at-x');
    http.get('/api/v1/me/wallet').subscribe();
    expect(ctrl.expectOne('/api/v1/me/wallet').request.headers.get('Authorization')).toBe('Bearer at-x');
    http.post('/api/v1/auth/login', {}).subscribe();
    expect((ctrl.expectOne('/api/v1/auth/login').request as HttpRequest<unknown>).headers.has('Authorization')).toBeFalse();
  });
});
