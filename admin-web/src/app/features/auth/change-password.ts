import { ChangeDetectionStrategy, Component, inject, signal } from '@angular/core';
import { FormBuilder, ReactiveFormsModule, Validators } from '@angular/forms';
import { Router } from '@angular/router';
import { AdminApi } from '../../core/api/admin-api';
import { AuthService } from '../../core/auth/auth.service';
import { homeRoute } from '../../core/nav';
import { ApiFailure, allMessages, call } from '../../core/ui/api-error';
import { SwalService } from '../../core/ui/swal.service';

/**
 * POST /admin/auth/password. Required before anything else when MustChangePassword is set (invited or reset staff).
 * Length rules are enforced by the server (12–128) — the form only checks that the fields are filled and match.
 */
@Component({
  selector: 'da-change-password',
  imports: [ReactiveFormsModule],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
  <div class="da-auth-wrap">
    <form class="da-card da-auth-card" [formGroup]="form" (ngSubmit)="submit()" novalidate aria-labelledby="cp-title">
      <h1 id="cp-title" class="h4 fw-bold">Change your password</h1>
      @if (auth.mustChangePassword()) {
        <p class="text-muted small">You signed in with a temporary password. Choose your own password (at least 12 characters) to continue.</p>
      }
      @if (failure(); as f) {
        <div class="alert alert-danger py-2 small" role="alert" data-testid="cp-error">
          @for (m of messages(); track m) { <div>{{ m }}</div> }
        </div>
      }
      @for (f of fields; track f.name) {
        <div class="mb-3">
          <label [for]="f.name" class="form-label">{{ f.label }}</label>
          <input [id]="f.name" type="password" class="form-control" [formControlName]="f.name" [attr.autocomplete]="f.auto"
                 [class.is-invalid]="invalid(f.name)" [attr.aria-invalid]="invalid(f.name)" [attr.data-testid]="'cp-' + f.name">
          <div class="invalid-feedback">{{ failure()?.fields?.[f.name]?.[0] || f.label + ' is required.' }}</div>
        </div>
      }
      <button type="submit" class="btn btn-admin-primary btn-touch w-100 btn-loading" [disabled]="busy()" data-testid="cp-submit">
        @if (busy()) { <span class="spinner-border" aria-hidden="true"></span> Saving… } @else { Save new password }
      </button>
      <button type="button" class="btn btn-link w-100 mt-2" (click)="auth.logout()">Sign out</button>
    </form>
  </div>`,
})
export class ChangePassword {
  protected readonly auth = inject(AuthService);
  private readonly api = inject(AdminApi);
  private readonly router = inject(Router);
  private readonly swal = inject(SwalService);
  protected readonly fields = [
    { name: 'CurrentPassword' as const, label: 'Current (temporary) password', auto: 'current-password' },
    { name: 'Password' as const, label: 'New password', auto: 'new-password' },
    { name: 'PasswordConfirmation' as const, label: 'Confirm new password', auto: 'new-password' },
  ];
  protected readonly form = inject(FormBuilder).nonNullable.group({
    CurrentPassword: ['', Validators.required], Password: ['', Validators.required], PasswordConfirmation: ['', Validators.required],
  });
  protected readonly busy = signal(false);
  protected readonly failure = signal<ApiFailure | null>(null);
  protected readonly submitted = signal(false);

  messages(): string[] {
    const f = this.failure();
    return f ? allMessages(f) : [];
  }

  invalid(name: 'CurrentPassword' | 'Password' | 'PasswordConfirmation'): boolean {
    return (this.submitted() && this.form.controls[name].invalid) || !!this.failure()?.fields[name];
  }

  async submit(): Promise<void> {
    this.submitted.set(true);
    if (this.form.invalid || this.busy()) {
      return;
    }
    this.busy.set(true);
    this.failure.set(null);
    try {
      await call(this.api.changePassword(this.form.getRawValue()));
      await this.auth.reloadProfile();
      await this.swal.success('Password updated');
      await this.router.navigateByUrl(homeRoute(p => this.auth.can(p)));
    } catch (e) {
      this.failure.set((e as { failure: ApiFailure }).failure);
    } finally {
      this.busy.set(false);
    }
  }
}
