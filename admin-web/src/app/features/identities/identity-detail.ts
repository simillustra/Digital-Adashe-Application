import { ChangeDetectionStrategy, Component, computed, inject, input } from '@angular/core';
import { RouterLink } from '@angular/router';
import { AdminApi } from '../../core/api/admin-api';
import type { AccountStatus } from '../../core/api/types';
import { AuthService } from '../../core/auth/auth.service';
import { ErrorState } from '../../core/ui/error-state';
import { NairaPipe, WhenPipe } from '../../core/ui/pipes';
import { Resource } from '../../core/ui/resource';
import { Skeleton } from '../../core/ui/skeleton';
import { StatusChip } from '../../core/ui/status-chip';
import { KycActions } from './kyc-actions';

/**
 * Identity detail (Admin Web PRD §5.1): profile, bank details, next-of-kin, Board Contributions, wallet
 * transactions, notifications. KYC decision buttons sit in a sticky bar (fixed at the bottom on phones, §12.2).
 * Which buttons appear depends only on the role's permissions and the current status from the API; the server
 * still validates every transition.
 */
@Component({
  selector: 'da-identity-detail',
  imports: [RouterLink, StatusChip, ErrorState, Skeleton, NairaPipe, WhenPipe],
  changeDetection: ChangeDetectionStrategy.OnPush,
  templateUrl: './identity-detail.html',
})
export class IdentityDetail {
  readonly uuid = input.required<string>();
  private readonly api = inject(AdminApi);
  protected readonly auth = inject(AuthService);
  private readonly kyc = inject(KycActions);
  protected readonly res = new Resource(() => this.api.identity(this.uuid()));
  protected readonly p = computed(() => this.res.data());
  protected readonly showKyc = computed(() => this.auth.can('identity.kyc.approve') && ['PENDING', 'REJECTED'].includes(this.p()?.KycStatus ?? ''));
  protected readonly canStatus = computed(() => this.auth.can('identity.status.write') && this.p()?.AccountStatus !== 'CLOSED');

  ngOnInit(): void {
    this.res.load();
  }

  async approve(): Promise<void> {
    if (await this.kyc.approve(this.p()!)) this.res.load();
  }

  async reject(): Promise<void> {
    if (await this.kyc.reject(this.p()!)) this.res.load();
  }

  async status(s: AccountStatus): Promise<void> {
    if (await this.kyc.setStatus(this.p()!, s)) this.res.load();
  }
}
