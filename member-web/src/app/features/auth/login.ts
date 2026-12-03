import { ChangeDetectionStrategy, Component, ElementRef, inject, signal, viewChild } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { AuthService } from '../../core/auth/auth.service';
import { safeReturnUrl } from '../../core/auth/guards';
import { apiFailure } from '../../core/ui/api-error';
import { Motion } from '../../core/ui/motion';
import { AuthCard } from './auth-card';
import { FormErrors } from './form-errors';

/** Login: Phone + Password + "Forgot password?" (Web PRD §7.2). */
@Component({
  selector: 'app-login',
  imports: [FormsModule, RouterLink, AuthCard],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `<app-auth-card title="Welcome back" subtitle="Sign in with your phone number.">
    @if (expired) { <div class="alert alert-warning py-2" role="status"><i class="mdi mdi-clock-alert-outline" aria-hidden="true"></i> Your session ended. Please sign in again.</div> }
    <form #formEl (ngSubmit)="submit()" novalidate>
      @if (errors.general(); as g) { <div class="alert alert-danger py-2" role="alert" data-testid="login-error">{{ g }}</div> }
      <div class="mb-3">
        <label class="form-label" for="phone">Phone number</label>
        <input id="phone" name="phone" class="form-control" type="tel" inputmode="tel" autocomplete="tel" placeholder="+2348012345678"
          [(ngModel)]="phone" required [class.is-invalid]="errors.field('Phone')" aria-describedby="phone-err" data-testid="login-phone">
        <div id="phone-err" class="invalid-feedback">{{ errors.field('Phone') }}</div>
      </div>
      <div class="mb-2">
        <label class="form-label" for="password">Password</label>
        <input id="password" name="password" class="form-control" type="password" autocomplete="current-password" [(ngModel)]="password" required
          [class.is-invalid]="errors.field('Password')" aria-describedby="pw-err" data-testid="login-password">
        <div id="pw-err" class="invalid-feedback">{{ errors.field('Password') }}</div>
      </div>
      <div class="text-end mb-3"><a routerLink="/forgot-password" class="small app-link-touch">Forgot password?</a></div>
      <button type="submit" class="btn btn-brand btn-touch w-100" [disabled]="busy()" [attr.aria-busy]="busy()" data-testid="login-submit">
        @if (busy()) { <span class="spinner-border spinner-border-sm" aria-hidden="true"></span> } Sign in
      </button>
    </form>
    <p class="text-center mt-4 mb-0">New to Digital Adashe? <a routerLink="/register" class="app-link-touch">Create an account</a></p>
  </app-auth-card>`,
})
export class Login {
  private readonly auth = inject(AuthService);
  private readonly router = inject(Router);
  private readonly route = inject(ActivatedRoute);
  private readonly motion = inject(Motion);
  private readonly formEl = viewChild<ElementRef<HTMLFormElement>>('formEl');
  readonly expired = this.route.snapshot.queryParamMap.has('expired');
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
      await this.auth.login(this.phone, this.password);
      await this.router.navigateByUrl(safeReturnUrl(this.route.snapshot.queryParamMap.get('returnUrl')));
    } catch (e) {
      this.errors.set(apiFailure(e));
      const el = this.formEl()?.nativeElement;
      if (el) {
        this.motion.attention(el, 'headShake');   // Web PRD §4.1 "Error shake — form validation"
      }
    } finally {
      this.busy.set(false);
    }
  }
}
