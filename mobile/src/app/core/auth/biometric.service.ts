import { Injectable, inject } from '@angular/core';
import { IS_NATIVE, BIOMETRIC, PREFERENCES } from '../native/plugins';
import { SecureStore } from '../native/secure-store';

/**
 * "Unlock with biometrics" (Mobile PRD §4.5, §5.1): offered once after the first login, toggled in Profile.
 * The flag lives in secure storage with the tokens (so logout clears it); "already offered" is a plain preference.
 * When enabled, a stored session is resumed only after Face ID / Touch ID / fingerprint succeeds (LockPage).
 * Browser builds have no biometrics: nothing is offered.
 */
@Injectable({ providedIn: 'root' })
export class BiometricService {
  private readonly native = inject(IS_NATIVE);
  private readonly plugin = inject(BIOMETRIC);
  private readonly prefs = inject(PREFERENCES);
  private readonly store = inject(SecureStore);

  async available(): Promise<boolean> {
    if (!this.native) {
      return false;
    }
    try {
      return (await this.plugin.checkBiometry()).isAvailable;
    } catch {
      return false;
    }
  }

  async enabled(): Promise<boolean> {
    return (await this.store.get<boolean>('biometricEnabled').catch(() => false)) === true;
  }

  /** Ask the OS for a biometric check. Resolves false when cancelled or failed. */
  async verify(reason: string): Promise<boolean> {
    try {
      await this.plugin.authenticate({ reason, cancelTitle: 'Use password', androidTitle: 'Digital Adashe', androidSubtitle: reason,
        allowDeviceCredential: false });
      return true;
    } catch {
      return false;
    }
  }

  /** Turning it on requires one successful check, so a member can't lock themselves out with a sensor that doesn't work. */
  async enable(): Promise<boolean> {
    if (!(await this.available()) || !(await this.verify('Confirm to unlock Digital Adashe with biometrics'))) {
      return false;
    }
    await this.store.set('biometricEnabled', true);
    return true;
  }

  async disable(): Promise<void> {
    await this.store.remove('biometricEnabled');
  }

  /** Offer once per install, after the first successful login (not on first launch). */
  async shouldOffer(): Promise<boolean> {
    if (!(await this.available()) || (await this.enabled())) {
      return false;
    }
    return (await this.prefs.get({ key: 'bioOffered' })).value !== '1';
  }

  async markOffered(): Promise<void> {
    await this.prefs.set({ key: 'bioOffered', value: '1' });
  }
}
