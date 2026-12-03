import { TestBed } from '@angular/core/testing';
import { provideRouter, Router } from '@angular/router';
import { KeychainAccess } from '@aparajita/capacitor-secure-storage';
import { environment } from '../../../environments/environment';
import { BiometricService } from '../auth/biometric.service';
import { SwalService } from '../ui/swal.service';
import { Feedback } from './feedback.service';
import { BIOMETRIC, IS_NATIVE, PREFERENCES, PUSH, SECURE_STORAGE } from './plugins';
import { DeviceOnlyPushTokenSink, PushService, PushTokenSink, pushTarget } from './push.service';
import { SecureStore } from './secure-store';

/** In-memory fakes of the Capacitor plugins (the real ones need a device). */
function fakeSecureStorage() {
  const data = new Map<string, unknown>();
  return {
    data,
    calls: [] as unknown[][],
    setSynchronize: jasmine.createSpy('setSynchronize').and.resolveTo(),
    setKeyPrefix: jasmine.createSpy('setKeyPrefix').and.resolveTo(),
    async get(k: string) { return data.has(k) ? data.get(k) : null; },
    async set(k: string, v: unknown, ...rest: unknown[]) { this.calls.push([k, v, ...rest]); data.set(k, v); },
    async remove(k: string) { data.delete(k); },
    async clear() { data.clear(); },
  };
}
function fakePrefs() {
  const m = new Map<string, string>();
  return { m, async get({ key }: { key: string }) { return { value: m.get(key) ?? null }; }, async set({ key, value }: { key: string; value: string }) { m.set(key, value); } };
}

describe('SecureStore', () => {
  afterEach(() => sessionStorage.clear());

  it('native: Keychain/Keystore plugin, no iCloud sync, app prefix, this-device-only access; clear() removes everything', async () => {
    const plugin = fakeSecureStorage();
    TestBed.configureTestingModule({ providers: [{ provide: IS_NATIVE, useValue: true }, { provide: SECURE_STORAGE, useValue: plugin }] });
    const s = TestBed.inject(SecureStore);
    await s.set('refreshToken', 'rt-1');
    expect(plugin.setSynchronize).toHaveBeenCalledWith(false);
    expect(plugin.setKeyPrefix).toHaveBeenCalledWith('da_');
    expect(plugin.calls[0]).toEqual(['refreshToken', 'rt-1', true, false, KeychainAccess.whenUnlockedThisDeviceOnly]);
    expect(await s.get('refreshToken')).toBe('rt-1');
    expect(sessionStorage.length).toBe(0);
    expect(localStorage.getItem('refreshToken')).toBeNull();
    await s.set('dashboardCache', { a: 1 });
    await s.clear();
    expect(plugin.data.size).toBe(0);
  });

  it('browser (dev/e2e): sessionStorage only, never localStorage', async () => {
    TestBed.configureTestingModule({ providers: [{ provide: IS_NATIVE, useValue: false }, { provide: SECURE_STORAGE, useValue: fakeSecureStorage() }] });
    const s = TestBed.inject(SecureStore);
    const before = localStorage.length;
    await s.set('refreshToken', 'rt-2');
    expect(sessionStorage.getItem('da.mobile.refreshToken')).toBe('"rt-2"');
    expect(localStorage.length).toBe(before);
    await s.clear();
    expect(sessionStorage.getItem('da.mobile.refreshToken')).toBeNull();
  });
});

describe('pushTarget (notification tap → screen)', () => {
  const uuid = '0f3c2b9e-1a2b-4c3d-8e9f-001122334455';
  it('board.graduated / reinsertion.completed open that Board detail', () => {
    expect(pushTarget({ type: 'board.graduated', BoardContributionUuid: uuid })).toBe(`/tabs/boards/${uuid}`);
    expect(pushTarget({ type: 'reinsertion.completed', BoardContributionUuid: uuid })).toBe(`/tabs/boards/${uuid}`);
    expect(pushTarget({ type: 'board.graduated' })).toBe('/tabs/boards');
  });
  it('payout → Wallet, kyc → Profile, unknown → Notifications; junk ids are ignored', () => {
    expect(pushTarget({ type: 'payout.credited' })).toBe('/tabs/wallet');
    expect(pushTarget({ TemplateKey: 'kyc.verified' })).toBe('/tabs/profile');
    expect(pushTarget({ type: 'something.else' })).toBe('/tabs/profile/notifications');
    expect(pushTarget({ type: 'board.graduated', BoardContributionUuid: '../../admin' })).toBe('/tabs/boards');
    expect(pushTarget(null)).toBe('/tabs/profile/notifications');
  });
});

describe('PushService', () => {
  let push: jasmine.SpyObj<{ requestPermissions: () => Promise<unknown>; checkPermissions: () => Promise<unknown>; register: () => Promise<void>; addListener: () => Promise<unknown> }>;
  let prefs: ReturnType<typeof fakePrefs>;
  const original = environment.pushEnabled;

  function setup(native = true) {
    push = jasmine.createSpyObj('push', ['requestPermissions', 'checkPermissions', 'register', 'addListener']);
    push.requestPermissions.and.resolveTo({ receive: 'granted' });
    push.checkPermissions.and.resolveTo({ receive: 'granted' });
    push.register.and.resolveTo();
    push.addListener.and.resolveTo({ remove: async () => undefined });
    prefs = fakePrefs();
    TestBed.configureTestingModule({ providers: [provideRouter([]),
      { provide: IS_NATIVE, useValue: native }, { provide: PUSH, useValue: push }, { provide: PREFERENCES, useValue: prefs },
      { provide: SECURE_STORAGE, useValue: fakeSecureStorage() }, { provide: PushTokenSink, useClass: DeviceOnlyPushTokenSink },
      { provide: SwalService, useValue: jasmine.createSpyObj('swal', ['toast']) }, { provide: Feedback, useValue: jasmine.createSpyObj('fb', ['light']) }] });
    return TestBed.inject(PushService);
  }
  afterEach(() => (environment.pushEnabled = original));

  it('never asks before KYC is verified or a BC exists (not on first launch)', async () => {
    const s = setup();
    expect(await s.requestInContext('PENDING', 0)).toBeFalse();
    expect(push.requestPermissions).not.toHaveBeenCalled();
  });

  it('asks once in context; registers only when the build enables push', async () => {
    const s = setup();
    environment.pushEnabled = false;
    expect(await s.requestInContext('VERIFIED', 0)).toBeFalse();
    expect(push.requestPermissions).toHaveBeenCalledTimes(1);
    expect(push.register).not.toHaveBeenCalled();           // no google-services.json → no register() (would crash Android)
    environment.pushEnabled = true;
    expect(await s.requestInContext('PENDING', 1)).toBeTrue();
    expect(push.requestPermissions).toHaveBeenCalledTimes(1); // asked once per install
    expect(push.register).toHaveBeenCalledTimes(1);
  });

  it('notification tap navigates to the mapped screen', async () => {
    const s = setup();
    const router = TestBed.inject(Router);
    spyOn(router, 'navigateByUrl').and.resolveTo(true);
    await s.start();
    const tap = push.addListener.calls.all().find(c => (c.args as unknown[])[0] === 'pushNotificationActionPerformed')!.args as unknown as [string, (a: unknown) => void];
    tap[1]({ notification: { data: { type: 'payout.credited' } } });
    expect(router.navigateByUrl).toHaveBeenCalledWith('/tabs/wallet');
  });

  it('browser build: no push at all', async () => {
    const s = setup(false);
    await s.start();
    expect(await s.requestInContext('VERIFIED', 3)).toBeFalse();
    expect(push.addListener).not.toHaveBeenCalled();
  });
});

describe('BiometricService', () => {
  function setup(verifyOk: boolean, available = true) {
    const plugin = { checkBiometry: jasmine.createSpy().and.resolveTo({ isAvailable: available }),
      authenticate: verifyOk ? jasmine.createSpy().and.resolveTo() : jasmine.createSpy().and.rejectWith(new Error('cancel')) };
    TestBed.configureTestingModule({ providers: [{ provide: IS_NATIVE, useValue: true }, { provide: BIOMETRIC, useValue: plugin },
      { provide: PREFERENCES, useValue: fakePrefs() }, { provide: SECURE_STORAGE, useValue: fakeSecureStorage() }] });
    return TestBed.inject(BiometricService);
  }

  it('turning it on requires one successful biometric check', async () => {
    const failing = setup(false);
    expect(await failing.enable()).toBeFalse();
    expect(await failing.enabled()).toBeFalse();
  });

  it('enabled after a successful check; offered only once', async () => {
    const b = setup(true);
    expect(await b.shouldOffer()).toBeTrue();
    await b.markOffered();
    expect(await b.shouldOffer()).toBeFalse();
    expect(await b.enable()).toBeTrue();
    expect(await b.enabled()).toBeTrue();
    await b.disable();
    expect(await b.enabled()).toBeFalse();
  });

  it('no sensor: never offered', async () => {
    expect(await setup(true, false).shouldOffer()).toBeFalse();
  });
});
