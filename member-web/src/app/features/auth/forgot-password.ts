import { ChangeDetectionStrategy, Component, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { RouterLink } from '@angular/router';
import { firstValueFrom } from 'rxjs';
import { MemberApi } from '../../core/api/member-api';
import { apiFailure } from '../../core/ui/api-error';
import { AuthCard } from './auth-card';
import { FormErrors } from './form-errors';

/** Forgot password: the server always answers the same message (no account enumeration). */
@Component({
  selector: 'app-forgot-password',
  imports: [FormsModule, RouterLink, AuthCard],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `<app-auth-card title="Forgot your password?" subtitle="Enter your phone number. If it belongs to an account, we email a reset link.">
    @if (sent(); as msg) {
      <div class="alert alert-success" role="status" data-testid="forgot-sent"><i class="mdi mdi-email-check-outline" aria-hidden="true"></i> {{ msg }}</div>
      <a routerLink="/login" class="btn btn-brand btn-touch w-100">Back to sign in</a>
    } @else {
      <form (ngSubmit)="submit()" novalidate>
        @if (errors.general(); as g) { <div class="alert alert-danger py-2" role="alert">{{ g }}</div> }
        <div class="mb-4">
          <label class="form-label" for="f-phone">Phone number</label>
          <input id="f-phone" name="phone" class="form-control" type="tel" inputmode="tel" autocomplete="tel" placeholder="+2348012345678"
            [(ngModel)]="phone" required [class.is-invalid]="errors.field('Phone')" aria-describedby="f-phone-err" data-testid="forgot-phone">
          <div id="f-phone-err" class="invalid-feedback">{{ errors.field('Phone') }}</div>
        </div>
        <button type="submit" class="btn btn-brand btn-touch w-100" [disabled]="busy()" [attr.aria-busy]="busy()" data-testid="forgot-submit">
          @if (busy()) { <span class="spinner-border spinner-border-sm" aria-hidden="true"></span> } Send reset link
        </button>
      </form>
      <p class="text-center mt-4 mb-0"><a routerLink="/login" class="app-link-touch">Back to sign in</a></p>
    }
  </app-auth-card>`,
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
      this.sent.set(await firstValueFrom(this.api.forgotPassword(this.phone)));
    } catch (e) {
      this.errors.set(apiFailure(e));
    } finally {
      this.busy.set(false);
    }
  }
}
