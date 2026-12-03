import { InjectionToken } from '@angular/core';
import { BiometricAuth } from '@aparajita/capacitor-biometric-auth';
import { SecureStorage } from '@aparajita/capacitor-secure-storage';
import { App } from '@capacitor/app';
import { Clipboard } from '@capacitor/clipboard';
import { Capacitor } from '@capacitor/core';
import { Haptics } from '@capacitor/haptics';
import { Network } from '@capacitor/network';
import { Preferences } from '@capacitor/preferences';
import { PushNotifications } from '@capacitor/push-notifications';
import { Share } from '@capacitor/share';

/**
 * Every Capacitor plugin the app uses, behind an injection token so unit tests can swap in fakes.
 * (Mobile PRD §6: App, Secure Storage, Push, Haptics, Share, Clipboard, Network, Biometric; Status bar / Splash /
 * Keyboard are configured in capacitor.config.ts.)
 */
export const IS_NATIVE = new InjectionToken<boolean>('IS_NATIVE', { factory: () => Capacitor.isNativePlatform() });
export const SECURE_STORAGE = new InjectionToken<typeof SecureStorage>('SECURE_STORAGE', { factory: () => SecureStorage });
export const PREFERENCES = new InjectionToken<typeof Preferences>('PREFERENCES', { factory: () => Preferences });
export const BIOMETRIC = new InjectionToken<typeof BiometricAuth>('BIOMETRIC', { factory: () => BiometricAuth });
export const NETWORK = new InjectionToken<typeof Network>('NETWORK', { factory: () => Network });
export const PUSH = new InjectionToken<typeof PushNotifications>('PUSH', { factory: () => PushNotifications });
export const HAPTICS = new InjectionToken<typeof Haptics>('HAPTICS', { factory: () => Haptics });
export const CLIPBOARD = new InjectionToken<typeof Clipboard>('CLIPBOARD', { factory: () => Clipboard });
export const SHARE = new InjectionToken<typeof Share>('SHARE', { factory: () => Share });
export const APP = new InjectionToken<typeof App>('APP', { factory: () => App });
