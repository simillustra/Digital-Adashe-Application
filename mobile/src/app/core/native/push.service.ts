import { Injectable, NgZone, inject } from '@angular/core';
import { Router } from '@angular/router';
import type { ActionPerformed, PushNotificationSchema, Token } from '@capacitor/push-notifications';
import { environment } from '../../../environments/environment';
import { SwalService } from '../ui/swal.service';
import { Feedback } from './feedback.service';
import { IS_NATIVE, PREFERENCES, PUSH } from './plugins';
import { SecureStore } from './secure-store';

/** Mobile PRD §4.6 notification types, plus the BC they concern when the provider sends it. */
export interface PushData { type?: string; TemplateKey?: string; BoardContributionUuid?: string; [k: string]: unknown }

/**
 * Where a tapped notification leads (Mobile PRD §4.6, §10 "board.graduated opens the correct Board detail"):
 * board.graduated / reinsertion.completed → that Board detail (or the Boards list), payout.credited → Wallet,
 * kyc.verified → Profile, anything else → Notifications.
 */
export function pushTarget(data: PushData | null | undefined): string {
  const type = String(data?.type ?? data?.TemplateKey ?? '');
  const bc = typeof data?.BoardContributionUuid === 'string' && /^[0-9a-f-]{36}$/i.test(data.BoardContributionUuid) ? data.BoardContributionUuid : null;
  if (type === 'board.graduated' || type === 'reinsertion.completed' || type.startsWith('bc.')) {
    return bc ? `/tabs/boards/${bc}` : '/tabs/boards';
  }
  if (type.startsWith('payout.')) {
    return '/tabs/wallet';
  }
  if (type.startsWith('kyc.')) {
    return '/tabs/profile';
  }
  return '/tabs/profile/notifications';
}

/**
 * Where the device token goes. No PRD defines a device-token endpoint or table yet (PHASE8_NOTES §4, open question Q24),
 * so the default sink only keeps the token on the device (secure storage, cleared on logout). Replace it with an
 * implementation that calls the backend once that endpoint exists — nothing else changes.
 */
export abstract class PushTokenSink {
  abstract register(token: string): Promise<void>;
}

@Injectable()
export class DeviceOnlyPushTokenSink extends PushTokenSink {
  private readonly store = inject(SecureStore);
  async register(token: string): Promise<void> {
    await this.store.set('pushToken', token);
  }
}

/**
 * Push hooks (Mobile PRD §1.2, §4.6, §6):
 *  - listeners are attached at start (tap → deep link; foreground arrival → toast + haptic + caller refresh);
 *  - permission is requested IN CONTEXT — only once the member's KYC is verified or they have a Board Contribution,
 *    never on first launch — and only once per install;
 *  - `register()` with FCM / APNs runs only when the build enables push (PUSH_ENABLED): on Android, registering without
 *    google-services.json crashes the app, so it stays off until the provider is configured.
 */
@Injectable({ providedIn: 'root' })
export class PushService {
  private readonly native = inject(IS_NATIVE);
  private readonly push = inject(PUSH);
  private readonly prefs = inject(PREFERENCES);
  private readonly sink = inject(PushTokenSink);
  private readonly router = inject(Router);
  private readonly zone = inject(NgZone);
  private readonly swal = inject(SwalService);
  private readonly feedback = inject(Feedback);
  private started = false;
  /** Called when a notification arrives in the foreground (e.g. refresh the unread badge). */
  onForeground: () => void = () => undefined;

  async start(): Promise<void> {
    if (!this.native || this.started) {
      return;
    }
    this.started = true;
    await this.push.addListener('registration', (t: Token) => void this.sink.register(t.value));
    await this.push.addListener('registrationError', () => undefined);
    await this.push.addListener('pushNotificationReceived', (n: PushNotificationSchema) => this.zone.run(() => {
      this.feedback.light();
      void this.swal.toast(n.title ?? 'New notification', 'info');
      this.onForeground();
    }));
    await this.push.addListener('pushNotificationActionPerformed', (a: ActionPerformed) => this.zone.run(() =>
      void this.router.navigateByUrl(pushTarget(a.notification.data as PushData))));
  }

  /** In context: KYC verified or at least one Board Contribution (Mobile PRD §4.6). Returns true when registered. */
  async requestInContext(kycStatus: string | undefined, boardCount: number): Promise<boolean> {
    if (!this.native || (kycStatus !== 'VERIFIED' && boardCount < 1)) {
      return false;
    }
    if ((await this.prefs.get({ key: 'pushAsked' })).value === '1') {
      return this.registerIfAllowed();
    }
    await this.prefs.set({ key: 'pushAsked', value: '1' });
    const perm = await this.push.requestPermissions();
    return perm.receive === 'granted' ? this.registerIfAllowed() : false;
  }

  private async registerIfAllowed(): Promise<boolean> {
    if (!environment.pushEnabled || (await this.push.checkPermissions()).receive !== 'granted') {
      return false;
    }
    await this.push.register();
    return true;
  }
}
