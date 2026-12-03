import { ChangeDetectionStrategy, Component, effect, inject, signal, untracked } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { firstValueFrom } from 'rxjs';
import { MemberApi } from '../../core/api/member-api';
import type { MemberProfile, MemberProfileUpdate } from '../../core/api/types';
import { AuthService } from '../../core/auth/auth.service';
import { apiFailure, call } from '../../core/ui/api-error';
import { PageHeader } from '../../core/ui/page-header';
import { DayPipe } from '../../core/ui/pipes';
import { Resource } from '../../core/ui/resource';
import { ErrorState, Skeleton } from '../../core/ui/states';
import { StatusChip } from '../../core/ui/status-chip';
import { SwalService, escapeHtml } from '../../core/ui/swal.service';
import { FormErrors } from '../auth/form-errors';

/**
 * Profile (Web PRD §7.9): read-only FullName, Phone, GovId, KYC status; editable email and next of kin;
 * bank details with a SweetAlert2 confirmation; change password; logout with a confirmation.
 */
@Component({
  selector: 'app-profile',
  imports: [FormsModule, PageHeader, StatusChip, DayPipe, Skeleton, ErrorState],
  changeDetection: ChangeDetectionStrategy.OnPush,
  templateUrl: './profile.html',
})
export class Profile {
  private readonly api = inject(MemberApi);
  private readonly swal = inject(SwalService);
  private readonly auth = inject(AuthService);
  readonly profile = new Resource<MemberProfile>(() => this.api.profile());

  contact = { Email: '', NextOfKinName: '', NextOfKinPhone: '', NextOfKinRelation: '' };
  bank = { BankName: '', BankAccountNumber: '', BankAccountName: '' };
  pw = { current: '', next: '', confirm: '' };
  readonly contactErrors = new FormErrors();
  readonly bankErrors = new FormErrors();
  readonly pwErrors = new FormErrors();
  readonly savingContact = signal(false);
  readonly savingPw = signal(false);

  constructor() {
    this.profile.load();
    // fill the forms whenever the server's profile arrives (first load, after a save)
    effect(() => {
      const p = this.profile.data();
      if (p) {
        untracked(() => this.fill(p));
      }
    });
  }

  private fill(p: MemberProfile): void {
    this.contact = { Email: p.Email ?? '', NextOfKinName: p.NextOfKinName ?? '', NextOfKinPhone: p.NextOfKinPhone ?? '', NextOfKinRelation: p.NextOfKinRelation ?? '' };
    this.bank = { BankName: p.BankName ?? '', BankAccountNumber: p.BankAccountNumber ?? '', BankAccountName: p.BankAccountName ?? '' };
  }

  async saveContact(): Promise<void> {
    this.savingContact.set(true);
    this.contactErrors.set(null);
    const body: MemberProfileUpdate = {
      Email: this.contact.Email.trim() || null, NextOfKinName: this.contact.NextOfKinName.trim() || null,
      NextOfKinPhone: this.contact.NextOfKinPhone.trim() || null, NextOfKinRelation: this.contact.NextOfKinRelation.trim() || null,
    };
    try {
      const p = await firstValueFrom(this.api.updateProfile(body));
      this.profile.data.set(p);
      void this.auth.reloadMe();
      await this.swal.toast('Profile updated');
    } catch (e) {
      this.contactErrors.set(apiFailure(e));
    } finally {
      this.savingContact.set(false);
    }
  }

  /** Bank details change where payouts are sent: confirm first (Web PRD §7.9 "bank details (with confirmation)"). */
  async saveBank(): Promise<void> {
    this.bankErrors.set(null);
    const b = { BankName: this.bank.BankName.trim(), BankAccountNumber: this.bank.BankAccountNumber.replace(/\s/g, ''), BankAccountName: this.bank.BankAccountName.trim() };
    const p = await this.swal.confirm({
      title: 'Update your bank details?',
      html: `Payouts will be sent to:<br><strong>${escapeHtml(b.BankAccountName || '—')}</strong><br>${escapeHtml(b.BankName || '—')} · <span class="font-mono">${escapeHtml(b.BankAccountNumber || '—')}</span>`,
      confirmText: 'Yes, update',
      icon: 'warning',
      action: () => call(this.api.updateProfile({ BankName: b.BankName || null, BankAccountNumber: b.BankAccountNumber || null, BankAccountName: b.BankAccountName || null })),
    });
    if (p) {
      this.profile.data.set(p);
      await this.swal.toast('Bank details updated');
    }
  }

  async changePassword(): Promise<void> {
    this.savingPw.set(true);
    this.pwErrors.set(null);
    try {
      const msg = await firstValueFrom(this.api.changePassword(this.pw.current, this.pw.next, this.pw.confirm));
      this.pw = { current: '', next: '', confirm: '' };
      await this.swal.success('Password changed', `${msg} You were signed out on your other devices.`);
    } catch (e) {
      this.pwErrors.set(apiFailure(e));
    } finally {
      this.savingPw.set(false);
    }
  }

  async logout(): Promise<void> {
    const ok = await this.swal.confirm({ title: 'Sign out?', text: 'You will need your phone number and password to sign in again.',
      confirmText: 'Sign out', action: async () => true });
    if (ok) {
      await this.auth.logout();
    }
  }
}
