import { Injectable, inject } from '@angular/core';
import { ImpactStyle, NotificationType } from '@capacitor/haptics';
import { SwalService } from '../ui/swal.service';
import { CLIPBOARD, HAPTICS, SHARE } from './plugins';

/**
 * Native feedback (Mobile PRD §2.4, §4.3): haptics on success / error / selection, clipboard + toast + light haptic for
 * "copy referral", the native share sheet for "share referral". Haptics never block or fail the action.
 */
@Injectable({ providedIn: 'root' })
export class Feedback {
  private readonly haptics = inject(HAPTICS);
  private readonly clipboard = inject(CLIPBOARD);
  private readonly share = inject(SHARE);
  private readonly swal = inject(SwalService);

  success(): void {
    this.haptics.notification({ type: NotificationType.Success }).catch(() => undefined);
  }
  error(): void {
    this.haptics.notification({ type: NotificationType.Error }).catch(() => undefined);
  }
  light(): void {
    this.haptics.impact({ style: ImpactStyle.Light }).catch(() => undefined);
  }
  selection(): void {
    this.haptics.selectionChanged().catch(() => undefined);
  }

  async copy(text: string, label = 'Copied!'): Promise<void> {
    try {
      await this.clipboard.write({ string: text });
      this.light();
      await this.swal.toast(label);
    } catch {
      this.error();
      await this.swal.toast('Could not copy — long-press the code to copy it.', 'error');
    }
  }

  /** Native share sheet; where sharing is unavailable (desktop browser) the code is copied instead. */
  async shareReferral(code: string, boardName: string): Promise<void> {
    const text = `Join me on Digital Adashe (${boardName}). Use my referral code ${code} when you create your Board Contribution.`;
    try {
      if ((await this.share.canShare()).value) {
        await this.share.share({ title: 'Join me on Digital Adashe', text, dialogTitle: 'Share your referral code' });
        this.light();
        return;
      }
    } catch (e) {
      if (String((e as Error)?.message ?? e).toLowerCase().includes('cancel')) {
        return;   // the member closed the sheet
      }
    }
    await this.copy(code, 'Sharing is unavailable here — code copied');
  }
}
