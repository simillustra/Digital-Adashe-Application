import { ChangeDetectionStrategy, Component, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { ActivatedRoute, RouterLink } from '@angular/router';
import { IonContent } from '@ionic/angular/standalone';
import { AuthService } from '../../core/auth/auth.service';
import { SessionFlow } from '../../core/auth/session-flow';
import { Feedback } from '../../core/native/feedback.service';
import { apiFailure } from '../../core/ui/api-error';
import { FormErrors } from './form-errors';

/** Login (Mobile PRD §5.1): phone + password, "Forgot password", server errors shown in place, error haptic. */
@Component({
  selector: 'app-login',
  imports: [IonContent, FormsModule, RouterLink],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `<ion-content class="app-auth-bg">
    <div class="app-auth">
      <div class="app-auth-brand"><span class="app-brand-mark" aria-hidden="true"><i class="mdi mdi-account-group"></i></span><span>Digital Adashe</span></div>
      <h1 class="app-auth-title">Welcome back</h1>
      @if (expired) { <p class="app-note-warn" role="status">Your session ended. Please sign in again.</p> }
      <form (ngSubmit)="submit()" novalidate>
        @if (errors.general(); as g) { <p class="app-form-error" role="alert" data-testid="login-error">{{ g }}</p> }
        <label class="app-label" for="phone">Phone number</label>
        <input id="phone" name="phone" class="app-input" type="tel" inputmode="tel" autocomplete="tel" placeholder="+2348012345678"
          [(ngModel)]="phone" [class.invalid]="errors.field('Phone')" aria-describedby="phone-err" data-testid="login-phone">
        <p id="phone-err" class="app-field-error">{{ errors.field('Phone') }}</p>
        <label class="app-label" for="password">Password</label>
        <input id="password" name="password" class="app-input" type="password" autocomplete="current-password" [(ngModel)]="password"
          [class.invalid]="errors.field('Password')" aria-describedby="pw-err" data-testid="login-password">
        <p id="pw-err" class="app-field-error">{{ errors.field('Password') }}</p>
        <a routerLink="/forgot-password" class="app-link app-link-right">Forgot password?</a>
        <button type="submit" class="app-btn app-btn-primary app-btn-block" [disabled]="busy()" [attr.aria-busy]="busy()" data-testid="login-submit">
          @if (busy()) { <span class="app-spinner" aria-hidden="true"></span> } Sign in</button>
      </form>
      <p class="app-auth-alt">New here? <a routerLink="/register" class="app-link" data-testid="to-register">Create an account</a></p>
    </div>
  </ion-content>`,
})
export class Login {
  private readonly auth = inject(AuthService);
  private readonly flow = inject(SessionFlow);
  private readonly feedback = inject(Feedback);
  readonly expired = inject(ActivatedRoute).snapshot.queryParamMap.has('expired');
  readonly errors = new FormErrors();
  readonly busy = signal(false);
  phone = '';
  password = '';

  async submit(): Promise<void> {
    if (this.busy()) {
      return;
    }
    this.busy.set(true);
    this.errors.set(null);
    try {
      await this.flow.afterSignIn(await this.auth.login(this.phone.trim(), this.password));
      this.password = '';
    } catch (e) {
      this.errors.set(apiFailure(e));
      this.feedback.error();
    } finally {
      this.busy.set(false);
    }
  }
}
