import { ChangeDetectionStrategy, Component, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { IonBackButton, IonButtons, IonContent, IonHeader, IonTitle, IonToolbar } from '@ionic/angular/standalone';
import { firstValueFrom } from 'rxjs';
import { MemberApi } from '../../core/api/member-api';
import { apiFailure } from '../../core/ui/api-error';
import { FormErrors } from './form-errors';

/** Forgot password (Mobile PRD §5.1): the backend sends the reset link; the answer is the same for every phone. */
@Component({
  selector: 'app-forgot-password',
  imports: [IonContent, IonHeader, IonToolbar, IonTitle, IonButtons, IonBackButton, FormsModule],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `<ion-header><ion-toolbar color="primary"><ion-buttons slot="start"><ion-back-button defaultHref="/login" text="" /></ion-buttons>
    <ion-title>Forgot password</ion-title></ion-toolbar></ion-header>
  <ion-content class="app-auth-bg"><div class="app-auth">
    @if (sent(); as msg) {
      <p class="app-note-ok" role="status" data-testid="forgot-sent"><i class="mdi mdi-email-check-outline" aria-hidden="true"></i> {{ msg }}</p>
    } @else {
      <p class="app-muted">Enter your phone number. If it belongs to an account, we send a reset link.</p>
      <form (ngSubmit)="submit()" novalidate>
        <label class="app-label" for="f-phone">Phone number</label>
        <input id="f-phone" name="phone" class="app-input" type="tel" inputmode="tel" autocomplete="tel" [(ngModel)]="phone"
          [class.invalid]="errors.field('Phone')" data-testid="forgot-phone">
        <p class="app-field-error">{{ errors.field('Phone') ?? errors.general() }}</p>
        <button type="submit" class="app-btn app-btn-primary app-btn-block" [disabled]="busy()" data-testid="forgot-submit">Send reset link</button>
      </form>
    }
  </div></ion-content>`,
})
export class ForgotPassword {
  private readonly api = inject(MemberApi);
  readonly errors = new FormErrors();
  readonly busy = signal(false);
  readonly sent = signal<string | null>(null);
  phone = '';

  async submit(): Promise<void> {
    this.busy.set(true);
    this.errors.set(null);
    try {
      this.sent.set(await firstValueFrom(this.api.forgotPassword(this.phone.trim())));
    } catch (e) {
      this.errors.set(apiFailure(e));
    } finally {
      this.busy.set(false);
    }
  }
}
