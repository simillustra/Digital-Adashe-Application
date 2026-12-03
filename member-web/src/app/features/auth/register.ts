import { ChangeDetectionStrategy, Component, ElementRef, inject, signal, viewChild } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { Router, RouterLink } from '@angular/router';
import type { GovIdType, RegisterRequest } from '../../core/api/types';
import { AuthService } from '../../core/auth/auth.service';
import { apiFailure } from '../../core/ui/api-error';
import { Motion } from '../../core/ui/motion';
import { SwalService } from '../../core/ui/swal.service';
import { AuthCard } from './auth-card';
import { FormErrors } from './form-errors';

/** Register: FullName, Phone, Email (optional), GovIdType, GovIdNumber, Password, Confirm (Web PRD §7.2). */
@Component({
  selector: 'app-register',
  imports: [FormsModule, RouterLink, AuthCard],
  changeDetection: ChangeDetectionStrategy.OnPush,
  templateUrl: './register.html',
})
export class Register {
  private readonly auth = inject(AuthService);
  private readonly router = inject(Router);
  private readonly swal = inject(SwalService);
  private readonly motion = inject(Motion);
  private readonly formEl = viewChild<ElementRef<HTMLFormElement>>('formEl');
  readonly errors = new FormErrors();
  readonly busy = signal(false);
  readonly govIdTypes: { value: GovIdType; label: string }[] = [
    { value: 'NIN', label: 'NIN (National Identification Number)' },
    { value: 'Passport', label: 'International passport' },
    { value: 'DriversLicense', label: "Driver's licence" },
  ];
  model = { FullName: '', Phone: '', Email: '', GovIdType: 'NIN' as GovIdType, GovIdNumber: '', Password: '', PasswordConfirmation: '' };

  async submit(): Promise<void> {
    if (this.busy()) {
      return;
    }
    this.busy.set(true);
    this.errors.set(null);
    const body: RegisterRequest = { ...this.model, Email: this.model.Email.trim() || null };
    try {
      await this.auth.register(body);
      await this.swal.success('Welcome to Digital Adashe', 'Your account is ready. Your identity will be verified (KYC) before you can create a Board Contribution.');
      await this.router.navigateByUrl('/app/dashboard');
    } catch (e) {
      this.errors.set(apiFailure(e));
      const el = this.formEl()?.nativeElement;
      if (el) {
        this.motion.attention(el, 'headShake');
      }
      el?.querySelector<HTMLElement>('.is-invalid')?.focus();
    } finally {
      this.busy.set(false);
    }
  }
}
