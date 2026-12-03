import { ChangeDetectionStrategy, Component, OnInit, inject, signal } from '@angular/core';
import { Router } from '@angular/router';
import { IonContent } from '@ionic/angular/standalone';
import { AuthService } from '../../core/auth/auth.service';
import { BiometricService } from '../../core/auth/biometric.service';
import { Feedback } from '../../core/native/feedback.service';

/**
 * Biometric unlock (Mobile PRD §4.5): a stored session is resumed only after Face ID / Touch ID / fingerprint.
 * "Use password instead" ends the stored session (secure storage cleared) and goes to login.
 */
@Component({
  selector: 'app-lock',
  imports: [IonContent],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `<ion-content class="app-auth-bg"><div class="app-auth app-lock">
    <span class="app-lock-icon" aria-hidden="true"><i class="mdi mdi-fingerprint"></i></span>
    <h1 class="app-auth-title">Unlock Digital Adashe</h1>
    @if (failed()) { <p class="app-form-error" role="alert">Not recognised. Try again or sign in with your password.</p> }
    <button type="button" class="app-btn app-btn-primary app-btn-block" (click)="unlock()" [disabled]="busy()" data-testid="unlock">Unlock</button>
    <button type="button" class="app-btn app-btn-outline app-btn-block" (click)="usePassword()" data-testid="use-password">Use password instead</button>
  </div></ion-content>`,
})
export class Lock implements OnInit {
  private readonly auth = inject(AuthService);
  private readonly bio = inject(BiometricService);
  private readonly router = inject(Router);
  private readonly feedback = inject(Feedback);
  readonly failed = signal(false);
  readonly busy = signal(false);

  ngOnInit(): void {
    void this.unlock();
  }

  async unlock(): Promise<void> {
    this.busy.set(true);
    try {
      if (await this.bio.verify('Unlock Digital Adashe')) {
        if (await this.auth.resume()) {
          this.feedback.success();
          await this.router.navigateByUrl('/tabs/home', { replaceUrl: true });
          return;
        }
        await this.router.navigateByUrl('/login?expired=1', { replaceUrl: true });
        return;
      }
      this.failed.set(true);
      this.feedback.error();
    } finally {
      this.busy.set(false);
    }
  }

  async usePassword(): Promise<void> {
    await this.auth.logout();
  }
}
