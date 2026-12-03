import { ChangeDetectionStrategy, Component, computed, effect, inject, signal, untracked } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { Location } from '@angular/common';
import { toSignal } from '@angular/core/rxjs-interop';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { firstValueFrom } from 'rxjs';
import { MemberApi } from '../../core/api/member-api';
import { apiFailure } from '../../core/ui/api-error';
import { SwalService } from '../../core/ui/swal.service';
import { AuthCard } from './auth-card';
import { FormErrors } from './form-errors';

/** The emailed link carries the token in the URL fragment (#token=…), which is never sent to a server or logged. */
export function tokenFromFragment(fragment: string | null | undefined): string {
  return new URLSearchParams((fragment ?? '').replace(/^#/, '')).get('token') ?? '';
}

@Component({
  selector: 'app-reset-password',
  imports: [FormsModule, RouterLink, AuthCard],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `<app-auth-card title="Choose a new password">
    @if (!token()) {
      <div class="alert alert-warning" role="alert" data-testid="reset-missing">This reset link is incomplete. Request a new one.</div>
      <a routerLink="/forgot-password" class="btn btn-brand btn-touch w-100">Request a new link</a>
    } @else {
      <form (ngSubmit)="submit()" novalidate>
        @if (errors.field('Token') || errors.general(); as g) { <div class="alert alert-danger py-2" role="alert" data-testid="reset-error">{{ g }}</div> }
        <div class="mb-3">
          <label class="form-label" for="n-pw">New password</label>
          <input id="n-pw" name="pw" class="form-control" type="password" autocomplete="new-password" [(ngModel)]="password" required
            [class.is-invalid]="errors.field('Password')" aria-describedby="n-pw-err">
          <div id="n-pw-err" class="invalid-feedback">{{ errors.field('Password') }}</div>
        </div>
        <div class="mb-4">
          <label class="form-label" for="n-pw2">Confirm new password</label>
          <input id="n-pw2" name="pw2" class="form-control" type="password" autocomplete="new-password" [(ngModel)]="confirmation" required
            [class.is-invalid]="errors.field('PasswordConfirmation')" aria-describedby="n-pw2-err">
          <div id="n-pw2-err" class="invalid-feedback">{{ errors.field('PasswordConfirmation') }}</div>
        </div>
        <button type="submit" class="btn btn-brand btn-touch w-100" [disabled]="busy()" [attr.aria-busy]="busy()" data-testid="reset-submit">
          @if (busy()) { <span class="spinner-border spinner-border-sm" aria-hidden="true"></span> } Save new password
        </button>
      </form>
    }
  </app-auth-card>`,
})
export class ResetPassword {
  private readonly api = inject(MemberApi);
  private readonly router = inject(Router);
  private readonly swal = inject(SwalService);
  private readonly fragment = toSignal(inject(ActivatedRoute).fragment, { initialValue: null });
  private readonly kept = signal('');
  /** The token, kept after it has been removed from the address bar. */
  readonly token = computed(() => tokenFromFragment(this.fragment()) || this.kept());
  readonly errors = new FormErrors();
  readonly busy = signal(false);
  password = '';
  confirmation = '';

  constructor() {
    const loc = inject(Location);
    // keep the token, then drop it from the address bar and history
    effect(() => {
      const t = tokenFromFragment(this.fragment());
      if (t) {
        untracked(() => {
          this.kept.set(t);
          loc.replaceState('/reset-password');
        });
      }
    });
  }

  async submit(): Promise<void> {
    this.busy.set(true);
    this.errors.set(null);
    try {
      const msg = await firstValueFrom(this.api.resetPassword(this.token(), this.password, this.confirmation));
      await this.swal.success('Password updated', msg);
      await this.router.navigateByUrl('/login');
    } catch (e) {
      this.errors.set(apiFailure(e));
    } finally {
      this.busy.set(false);
    }
  }
}
