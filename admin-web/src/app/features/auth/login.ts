import { ChangeDetectionStrategy, Component, inject, signal } from '@angular/core';
import { FormBuilder, ReactiveFormsModule, Validators } from '@angular/forms';
import { ActivatedRoute, Router } from '@angular/router';
import { AuthService } from '../../core/auth/auth.service';
import { homeRoute } from '../../core/nav';
import { ApiFailure, apiFailure } from '../../core/ui/api-error';

/** Staff login — POST /admin/auth/login. Centred card ≤ 420 px (Responsive PRD §3.6). */
@Component({
  selector: 'da-login',
  imports: [ReactiveFormsModule],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
  <div class="da-auth-wrap">
    <form class="da-card da-auth-card" [formGroup]="form" (ngSubmit)="submit()" novalidate aria-labelledby="login-title">
      <div class="text-center mb-3">
        <i class="mdi mdi-shield-account text-success" style="font-size:2.5rem" aria-hidden="true"></i>
        <h1 id="login-title" class="h4 fw-bold mb-0">Admin Console</h1>
        <p class="text-muted small mb-0">Digital Adashe Cooperative</p>
      </div>
      @if (expired()) { <div class="alert alert-warning py-2 small" role="status">Your session ended. Please sign in again.</div> }
      @if (failure(); as f) {
        <div class="alert alert-danger py-2 small" role="alert" data-testid="login-error"><i class="mdi mdi-alert-circle-outline" aria-hidden="true"></i> {{ f.message }}</div>
      }
      <div class="mb-3">
        <label for="email" class="form-label">Email</label>
        <input id="email" type="email" class="form-control" formControlName="Email" autocomplete="username" inputmode="email"
               [class.is-invalid]="invalid('Email')" [attr.aria-invalid]="invalid('Email')" aria-describedby="email-err" data-testid="login-email">
        <div id="email-err" class="invalid-feedback">{{ fieldError('Email') || 'Enter your email address.' }}</div>
      </div>
      <div class="mb-3">
        <label for="password" class="form-label">Password</label>
        <div class="input-group">
          <input id="password" [type]="show() ? 'text' : 'password'" class="form-control" formControlName="Password" autocomplete="current-password"
                 [class.is-invalid]="invalid('Password')" [attr.aria-invalid]="invalid('Password')" aria-describedby="pw-err" data-testid="login-password">
          <button type="button" class="btn btn-outline-secondary btn-touch" (click)="show.set(!show())" [attr.aria-label]="show() ? 'Hide password' : 'Show password'" [attr.aria-pressed]="show()">
            <i class="mdi" [class]="show() ? 'mdi mdi-eye-off-outline' : 'mdi mdi-eye-outline'" aria-hidden="true"></i>
          </button>
          <div id="pw-err" class="invalid-feedback">{{ fieldError('Password') || 'Enter your password.' }}</div>
        </div>
      </div>
      <button type="submit" class="btn btn-admin-primary btn-touch w-100 btn-loading" [disabled]="busy()" [attr.aria-busy]="busy()" data-testid="login-submit">
        @if (busy()) { <span class="spinner-border" aria-hidden="true"></span> Signing in… } @else { Sign in }
      </button>
    </form>
  </div>`,
})
export class Login {
  private readonly auth = inject(AuthService);
  private readonly router = inject(Router);
  private readonly route = inject(ActivatedRoute);
  protected readonly form = inject(FormBuilder).nonNullable.group({
    Email: ['', [Validators.required, Validators.email]],
    Password: ['', Validators.required],
  });
  protected readonly busy = signal(false);
  protected readonly show = signal(false);
  protected readonly failure = signal<ApiFailure | null>(null);
  protected readonly submitted = signal(false);
  protected readonly expired = signal(this.route.snapshot.queryParamMap.has('expired'));

  invalid(name: 'Email' | 'Password'): boolean {
    const c = this.form.controls[name];
    return (this.submitted() || c.touched) && c.invalid || !!this.failure()?.fields[name];
  }

  fieldError(name: string): string | null {
    return this.failure()?.fields[name]?.[0] ?? null;
  }

  async submit(): Promise<void> {
    this.submitted.set(true);
    if (this.form.invalid || this.busy()) {
      this.form.markAllAsTouched();
      return;
    }
    this.busy.set(true);
    this.failure.set(null);
    try {
      const me = await this.auth.login(this.form.getRawValue().Email.trim(), this.form.getRawValue().Password);
      const back = this.route.snapshot.queryParamMap.get('returnUrl');
      const target = me.MustChangePassword ? '/change-password'
        : back && back.startsWith('/') && !back.startsWith('//') ? back : homeRoute(p => this.auth.can(p));
      await this.router.navigateByUrl(target);
    } catch (e) {
      this.failure.set(apiFailure(e));
      this.form.controls.Password.reset();
    } finally {
      this.busy.set(false);
    }
  }
}
