import { Injectable, inject } from '@angular/core';
import { AdminApi } from '../../core/api/admin-api';
import type { AccountStatus, IdentitySummary } from '../../core/api/types';
import { call } from '../../core/ui/api-error';
import { SwalService, escapeHtml } from '../../core/ui/swal.service';

interface Target { Uuid?: string; FullName?: string; Phone?: string }

/**
 * KYC and account-status decisions (Admin Web PRD §5.2): Approve → SweetAlert2 confirm; Reject → reason required.
 * The server decides whether the transition is allowed and sends kyc.verified / kyc.rejected; a refusal (422)
 * is shown inside the dialog. Returns the updated identity, or null when cancelled.
 */
@Injectable({ providedIn: 'root' })
export class KycActions {
  private readonly api = inject(AdminApi);
  private readonly swal = inject(SwalService);

  async approve(p: Target): Promise<IdentitySummary | null> {
    const r = await this.swal.confirm({
      title: 'Approve KYC?',
      html: `<strong>${escapeHtml(p.FullName ?? '')}</strong><br><span class="text-muted">${escapeHtml(p.Phone ?? '')}</span><br><br>The member becomes <strong>VERIFIED</strong> and is notified.`,
      confirmText: 'Approve',
      action: () => call(this.api.setKyc(p.Uuid!, { KycStatus: 'VERIFIED' })),
    });
    if (r) {
      await this.swal.success('KYC approved', `${escapeHtml(p.FullName ?? '')} is now VERIFIED.`);
    }
    return r?.value ?? null;
  }

  async reject(p: Target): Promise<IdentitySummary | null> {
    const r = await this.swal.confirm({
      title: 'Reject KYC?',
      html: `<strong>${escapeHtml(p.FullName ?? '')}</strong> will be told why.`,
      confirmText: 'Reject',
      danger: true,
      input: { label: 'Reason (sent to the member)', placeholder: 'e.g. ID photo unreadable', type: 'textarea', required: 'A reason is required to reject.' },
      action: reason => call(this.api.setKyc(p.Uuid!, { KycStatus: 'REJECTED', Reason: reason })),
    });
    if (r) {
      await this.swal.success('KYC rejected', 'The member has been notified.');
    }
    return r?.value ?? null;
  }

  async setStatus(p: Target, status: AccountStatus): Promise<IdentitySummary | null> {
    const verbs: Record<AccountStatus, string> = { SUSPENDED: 'Suspend', ACTIVE: 'Re-activate', CLOSED: 'Close' };
    const r = await this.swal.confirm({
      title: `${verbs[status]} account?`,
      html: status === 'ACTIVE' ? `${escapeHtml(p.FullName ?? '')} will be able to sign in again.`
        : `${escapeHtml(p.FullName ?? '')} is signed out everywhere and cannot sign in${status === 'CLOSED' ? ' — closing is final' : ''}.`,
      confirmText: verbs[status],
      danger: status !== 'ACTIVE',
      input: { label: 'Reason (audit log)', type: 'textarea', required: 'A reason is required.' },
      action: reason => call(this.api.setAccountStatus(p.Uuid!, { AccountStatus: status, Reason: reason })),
    });
    if (r) {
      await this.swal.success(`Account ${status.toLowerCase()}`);
    }
    return r?.value ?? null;
  }
}
