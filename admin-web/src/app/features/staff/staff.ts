import { ChangeDetectionStrategy, Component, computed, inject, signal } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { FormBuilder, FormsModule, ReactiveFormsModule, Validators } from '@angular/forms';
import { ActivatedRoute, Router } from '@angular/router';
import { AdminApi } from '../../core/api/admin-api';
import type { AdminRole, StaffQuery, StaffUser } from '../../core/api/types';
import { AuthService } from '../../core/auth/auth.service';
import { ApiFailure, call } from '../../core/ui/api-error';
import { EmptyState } from '../../core/ui/empty-state';
import { FilterPanel } from '../../core/ui/filter-panel';
import { ErrorState } from '../../core/ui/error-state';
import { Pager } from '../../core/ui/pager';
import { WhenPipe } from '../../core/ui/pipes';
import { Resource } from '../../core/ui/resource';
import { Skeleton } from '../../core/ui/skeleton';
import { StatusChip } from '../../core/ui/status-chip';
import { SwalService, escapeHtml } from '../../core/ui/swal.service';

/** The AdminRole enum of the contract (openapi.yaml) — values only, no rules. */
export const ROLES: AdminRole[] = ['SUPER_ADMIN', 'CEO', 'NETWORK_ADMIN', 'IDENTITY_OFFICER', 'TREASURER', 'RISK_MANAGER', 'MEMBER_WELFARE'];

/**
 * Staff users (Admin Web PRD §2.3, §10.1): list, invite (one-time temporary password), change role,
 * activate / deactivate, force password reset. Rules such as "cannot deactivate the last Super Admin" are the
 * server's: its 422 is shown in the dialog.
 */
@Component({
  selector: 'da-staff',
  imports: [FormsModule, ReactiveFormsModule, StatusChip, EmptyState, ErrorState, Skeleton, Pager, WhenPipe, FilterPanel],
  changeDetection: ChangeDetectionStrategy.OnPush,
  templateUrl: './staff.html',
})
export class Staff {
  private readonly api = inject(AdminApi);
  private readonly route = inject(ActivatedRoute);
  private readonly router = inject(Router);
  private readonly swal = inject(SwalService);
  protected readonly auth = inject(AuthService);
  protected readonly roles = ROLES;
  protected readonly canWrite = computed(() => this.auth.can('staff.write'));
  private readonly params = toSignal(this.route.queryParamMap, { requireSync: true });
  protected readonly query = computed<StaffQuery>(() => {
    const p = this.params();
    const active = p.get('is_active');
    return {
      role: (p.get('role') as AdminRole) ?? undefined,
      is_active: active === null ? undefined : active === 'true',
      search: p.get('search') ?? undefined,
      page: Number(p.get('page') ?? 1), per_page: 20,
    };
  });
  protected readonly res = new Resource(() => this.api.staffUsers(this.query()));
  protected filters = { role: '', is_active: '', search: '' };

  protected readonly inviteOpen = signal(false);
  protected readonly inviteBusy = signal(false);
  protected readonly inviteFailure = signal<ApiFailure | null>(null);
  protected readonly inviteSubmitted = signal(false);
  protected readonly invite = inject(FormBuilder).nonNullable.group({
    FullName: ['', Validators.required], Email: ['', [Validators.required, Validators.email]], Phone: [''], Role: ['' as AdminRole | '', Validators.required],
  });

  protected activeFilters(): number {
    return Object.values(this.filters).filter(v => String(v).trim() !== '').length;
  }

  constructor() {
    this.route.queryParamMap.subscribe(p => {
      this.filters = { role: p.get('role') ?? '', is_active: p.get('is_active') ?? '', search: p.get('search') ?? '' };
      this.res.load();
    });
  }

  apply(): void {
    const f = this.filters;
    void this.router.navigate([], { queryParams: { role: f.role || null, is_active: f.is_active || null, search: f.search.trim() || null, page: null } });
  }

  goto(n: number): void {
    void this.router.navigate([], { queryParams: { page: n }, queryParamsHandling: 'merge' });
  }

  inviteInvalid(name: 'FullName' | 'Email' | 'Role'): boolean {
    return (this.inviteSubmitted() && this.invite.controls[name].invalid) || !!this.inviteFailure()?.fields[name];
  }

  async sendInvite(): Promise<void> {
    this.inviteSubmitted.set(true);
    if (this.invite.invalid || this.inviteBusy()) {
      return;
    }
    this.inviteBusy.set(true);
    this.inviteFailure.set(null);
    try {
      const v = this.invite.getRawValue();
      const r = await call(this.api.inviteStaff({ FullName: v.FullName.trim(), Email: v.Email.trim(), Phone: v.Phone.trim() || undefined, Role: v.Role as AdminRole }));
      await this.swal.secret('Staff user invited', `Give ${r.FullName} (${r.Email}) this temporary password:`, r.TemporaryPassword!);
      this.invite.reset();
      this.inviteSubmitted.set(false);
      this.inviteOpen.set(false);
      this.res.load();
    } catch (e) {
      this.inviteFailure.set((e as { failure: ApiFailure }).failure);
    } finally {
      this.inviteBusy.set(false);
    }
  }

  async changeRole(u: StaffUser, role: string): Promise<void> {
    if (role === u.Role) {
      return;
    }
    const r = await this.swal.confirm({
      title: 'Change role?',
      html: `<strong>${escapeHtml(u.FullName ?? '')}</strong>: ${escapeHtml(u.Role ?? '')} → <strong>${escapeHtml(role)}</strong><br>It takes effect on their next request.`,
      confirmText: 'Change role',
      action: () => call(this.api.updateStaff(u.Uuid!, { Role: role as AdminRole })),
    });
    if (r) {
      await this.swal.success('Role changed');
    }
    this.res.load();   // also resets the select if cancelled or refused
  }

  async setActive(u: StaffUser, active: boolean): Promise<void> {
    const r = await this.swal.confirm({
      title: active ? 'Activate staff user?' : 'Deactivate staff user?',
      html: active ? `${escapeHtml(u.FullName ?? '')} will be able to sign in again.`
        : `${escapeHtml(u.FullName ?? '')} is signed out everywhere and cannot sign in.`,
      confirmText: active ? 'Activate' : 'Deactivate',
      danger: !active,
      action: () => call(this.api.updateStaff(u.Uuid!, { IsActive: active })),
    });
    if (r) {
      await this.swal.success(active ? 'Staff user activated' : 'Staff user deactivated');
      this.res.load();
    }
  }

  async resetPassword(u: StaffUser): Promise<void> {
    const r = await this.swal.confirm({
      title: 'Reset password?',
      html: `${escapeHtml(u.FullName ?? '')} is signed out and must change the new temporary password at next sign-in.`,
      confirmText: 'Reset password',
      danger: true,
      action: () => call(this.api.resetStaffPassword(u.Uuid!)),
    });
    if (r) {
      await this.swal.secret('Password reset', `Give ${u.FullName} this temporary password:`, r.value.TemporaryPassword!);
      this.res.load();
    }
  }

  isMe(u: StaffUser): boolean {
    return u.Email === this.auth.me()?.Email;
  }
}
