import { ChangeDetectionStrategy, Component, effect, inject, untracked } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { IonContent } from '@ionic/angular/standalone';
import { MemberApi } from '../../core/api/member-api';
import type { MemberProfile } from '../../core/api/types';
import { TopBar } from '../../core/layout/top-bar';
import { Feedback } from '../../core/native/feedback.service';
import { call } from '../../core/ui/api-error';
import { Resource } from '../../core/ui/resource';
import { ErrorState, Skeleton } from '../../core/ui/states';
import { SwalService, escapeHtml } from '../../core/ui/swal.service';

/** Bank details — where payouts go; saving asks for confirmation first (SweetAlert2), validation errors stay in the dialog. */
@Component({
  selector: 'app-bank-details',
  imports: [IonContent, FormsModule, TopBar, Skeleton, ErrorState],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `<app-top-bar title="Bank details" back="/tabs/profile" [bell]="false" />
  <ion-content class="app-page"><div class="app-pad">
    @if (profile.loading()) { <app-skeleton [rows]="3" [height]="48" /> }
    @else if (profile.error()) { <app-error-state [failure]="profile.error()" (retry)="profile.load()" /> }
    @else {
      <form class="app-card" (ngSubmit)="save()" novalidate>
        <p class="app-small app-muted">Payouts are sent to this account.</p>
        <label class="app-label" for="b-name">Bank</label>
        <input id="b-name" name="bank" class="app-input" [(ngModel)]="model.BankName" data-testid="b-BankName">
        <label class="app-label" for="b-acct">Account number (10 digits)</label>
        <input id="b-acct" name="acct" class="app-input" inputmode="numeric" [(ngModel)]="model.BankAccountNumber" data-testid="b-BankAccountNumber">
        <label class="app-label" for="b-holder">Account name</label>
        <input id="b-holder" name="holder" class="app-input" [(ngModel)]="model.BankAccountName" data-testid="b-BankAccountName">
        <button type="submit" class="app-btn app-btn-primary app-btn-block app-mt" data-testid="save-bank">Save bank details</button>
      </form>
    }
  </div></ion-content>`,
})
export class BankDetails {
  private readonly api = inject(MemberApi);
  private readonly swal = inject(SwalService);
  private readonly feedback = inject(Feedback);
  readonly profile = new Resource<MemberProfile>(() => this.api.profile());
  model = { BankName: '', BankAccountNumber: '', BankAccountName: '' };

  constructor() {
    this.profile.load();
    effect(() => {
      const p = this.profile.data();
      if (p) {
        untracked(() => (this.model = { BankName: p.BankName ?? '', BankAccountNumber: p.BankAccountNumber ?? '', BankAccountName: p.BankAccountName ?? '' }));
      }
    });
  }

  async save(): Promise<void> {
    const b = { BankName: this.model.BankName.trim(), BankAccountNumber: this.model.BankAccountNumber.replace(/\s/g, ''), BankAccountName: this.model.BankAccountName.trim() };
    const p = await this.swal.confirm({
      title: 'Update your bank details?', icon: 'warning', confirmText: 'Yes, update',
      html: `Payouts will be sent to:<br><strong>${escapeHtml(b.BankAccountName || '—')}</strong><br>${escapeHtml(b.BankName || '—')} · ${escapeHtml(b.BankAccountNumber || '—')}`,
      action: () => call(this.api.updateProfile({ BankName: b.BankName || null, BankAccountNumber: b.BankAccountNumber || null, BankAccountName: b.BankAccountName || null })),
    });
    if (p) {
      this.profile.data.set(p);
      this.feedback.success();
      await this.swal.toast('Bank details updated');
    }
  }
}
