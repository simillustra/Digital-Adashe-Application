import { KeychainAccess } from '@aparajita/capacitor-secure-storage';
import { Injectable, inject } from '@angular/core';
import { IS_NATIVE, SECURE_STORAGE } from './plugins';

/** Everything this app keeps about a member's session. Logout removes all of it (Mobile PRD §4.5). */
export type SecureKey = 'refreshToken' | 'biometricEnabled' | 'dashboardCache' | 'pushToken';
const KEYS: SecureKey[] = ['refreshToken', 'biometricEnabled', 'dashboardCache', 'pushToken'];
const WEB_PREFIX = 'da.mobile.';

/**
 * Secure token storage (Mobile PRD §1.2, §4.5, §6):
 *  - native: iOS Keychain / Android Keystore-encrypted storage (@aparajita/capacitor-secure-storage), never synced to
 *    iCloud, prefixed per app. Capacitor Preferences is NOT used for secrets (it is plain SharedPreferences / UserDefaults);
 *  - browser (dev server / e2e only): sessionStorage, like the member web — gone when the tab closes, never localStorage.
 * The access token is never stored anywhere: it lives in memory (AuthService).
 */
@Injectable({ providedIn: 'root' })
export class SecureStore {
  private readonly native = inject(IS_NATIVE);
  private readonly plugin = inject(SECURE_STORAGE);
  private ready: Promise<void> | null = null;

  private init(): Promise<void> {
    return (this.ready ??= this.native
      ? Promise.all([this.plugin.setSynchronize(false), this.plugin.setKeyPrefix('da_')]).then(() => undefined)
      : Promise.resolve());
  }

  async get<T = string>(key: SecureKey): Promise<T | null> {
    await this.init();
    if (this.native) {
      return ((await this.plugin.get(key)) as T | null) ?? null;
    }
    const raw = sessionStorage.getItem(WEB_PREFIX + key);
    return raw === null ? null : (JSON.parse(raw) as T);
  }

  async set(key: SecureKey, value: unknown): Promise<void> {
    await this.init();
    if (this.native) {
      // iOS: readable only while unlocked, never restored onto another device from a backup
      await this.plugin.set(key, value as never, true, false, KeychainAccess.whenUnlockedThisDeviceOnly);
    } else {
      sessionStorage.setItem(WEB_PREFIX + key, JSON.stringify(value));
    }
  }

  async remove(key: SecureKey): Promise<void> {
    await this.init();
    if (this.native) {
      await this.plugin.remove(key);
    } else {
      sessionStorage.removeItem(WEB_PREFIX + key);
    }
  }

  /** Logout: every key this app stores goes (tokens, biometric flag, cached dashboard, push token). */
  async clear(): Promise<void> {
    await this.init();
    if (this.native) {
      await this.plugin.clear();
    } else {
      KEYS.forEach(k => sessionStorage.removeItem(WEB_PREFIX + k));
    }
  }
}
