import { ChangeDetectionStrategy, Component, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { IonContent } from '@ionic/angular/standalone';
import { firstValueFrom } from 'rxjs';
import { MemberApi } from '../../core/api/member-api';
import { TopBar } from '../../core/layout/top-bar';
import { Feedback } from '../../core/native/feedback.service';
import { apiFailure } from '../../core/ui/api-error';
import { SwalService } from '../../core/ui/swal.service';
import { FormErrors } from '../auth/form-errors';

/** Change password (POST /me/password): other sessions are revoked by the server; this one stays signed in. */
@Component({
  selector: 'app-change-password',
  imports: [IonContent, FormsModule, TopBar],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `<app-top-bar title="Change password" back="/tabs/profile" [bell]="false" />
  <ion-content class="app-page"><div class="app-pad">
    <form class="app-card" (ngSubmit)="submit()" novalidate>
      @if (errors.general(); as g) { <p class="app-form-error" role="alert" data-testid="pw-error">{{ g }}</p> }
      <label class="app-label" for="pw-c">Current password</label>
      <input id="pw-c" name="c" class="app-input" type="password" autocomplete="current-password" [(ngModel)]="current" [class.invalid]="errors.field('CurrentPassword')" data-testid="pw-current">
      <p class="app-field-error">{{ errors.field('CurrentPassword') }}</p>
      <label class="app-label" for="pw-n">New password (8+ characters)</label>
      <input id="pw-n" name="n" class="app-input" type="password" autocomplete="new-password" [(ngModel)]="next" [class.invalid]="errors.field('Password')" data-testid="pw-new">
      <p class="app-field-error">{{ errors.field('Password') }}</p>
      <label class="app-label" for="pw-k">Confirm new password</label>
      <input id="pw-k" name="k" class="app-input" type="password" autocomplete="new-password" [(ngModel)]="confirm" [class.invalid]="errors.field('PasswordConfirmation')" data-testid="pw-confirm">
      <p class="app-field-error">{{ errors.field('PasswordConfirmation') }}</p>
      <button type="submit" class="app-btn app-btn-primary app-btn-block" [disabled]="busy()" data-testid="pw-submit">Change password</button>
    </form>
  </div></ion-content>`,
})
export class ChangePassword {
  private readonly api = inject(MemberApi);
  private readonly swal = inject(SwalService);
  private readonly feedback = inject(Feedback);
  readonly errors = new FormErrors();
  readonly busy = signal(false);
  current = '';
  next = '';
  confirm = '';

  async submit(): Promise<void> {
    this.busy.set(true);
    this.errors.set(null);
    try {
      const msg = await firstValueFrom(this.api.changePassword(this.current, this.next, this.confirm));
      this.current = this.next = this.confirm = '';
      this.feedback.success();
      await this.swal.success('Password changed', `${msg} You were signed out on your other devices.`);
    } catch (e) {
      this.errors.set(apiFailure(e));
      this.feedback.error();
    } finally {
      this.busy.set(false);
    }
  }
}
