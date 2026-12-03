import { Injectable, inject } from '@angular/core';
import { Router } from '@angular/router';
import type { Me } from '../api/types';
import { Feedback } from '../native/feedback.service';
import { PushService } from '../native/push.service';
import { SwalService } from '../ui/swal.service';
import { BiometricService } from './biometric.service';

/**
 * After a successful login / register (Mobile PRD §5.1): optional biometric enrolment prompt (once) → push permission in
 * context (KYC verified or a Board Contribution — §4.6) → Home tab.
 */
@Injectable({ providedIn: 'root' })
export class SessionFlow {
  private readonly bio = inject(BiometricService);
  private readonly swal = inject(SwalService);
  private readonly push = inject(PushService);
  private readonly feedback = inject(Feedback);
  private readonly router = inject(Router);

  async afterSignIn(me: Me): Promise<void> {
    this.feedback.success();
    if (await this.bio.shouldOffer()) {
      await this.bio.markOffered();
      const yes = await this.swal.confirm({ title: 'Unlock with biometrics?', icon: 'question',
        text: 'Use Face ID, Touch ID or your fingerprint to open Digital Adashe next time. You can change this in Profile.',
        confirmText: 'Turn on', action: async () => true });
      if (yes && (await this.bio.enable())) {
        await this.swal.toast('Biometric unlock is on');
      }
    }
    void this.push.requestInContext(me.KycStatus, me.BoardContributionCount);
    await this.router.navigateByUrl('/tabs/home', { replaceUrl: true });
  }
}
