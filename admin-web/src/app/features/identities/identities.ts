import { ChangeDetectionStrategy, Component, computed, inject } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { FormsModule } from '@angular/forms';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { switchMap } from 'rxjs';
import { AdminApi } from '../../core/api/admin-api';
import type { AdminIdentityListItem, IdentityQuery } from '../../core/api/types';
import { AuthService } from '../../core/auth/auth.service';
import { EmptyState } from '../../core/ui/empty-state';
import { FilterPanel } from '../../core/ui/filter-panel';
import { ErrorState } from '../../core/ui/error-state';
import { Pager } from '../../core/ui/pager';
import { NairaPipe, WhenPipe } from '../../core/ui/pipes';
import { Resource } from '../../core/ui/resource';
import { Skeleton } from '../../core/ui/skeleton';
import { StatusChip } from '../../core/ui/status-chip';
import { KycActions } from './kyc-actions';

/**
 * Personal Identities (Admin Web PRD §5.1) and the KYC queue (§5.2, `queue: true` = kyc_status PENDING, oldest
 * first — the server orders it). Filters live in the URL so a filtered view can be shared or reloaded.
 */
@Component({
  selector: 'da-identities',
  imports: [FormsModule, RouterLink, StatusChip, EmptyState, ErrorState, Skeleton, Pager, NairaPipe, WhenPipe, FilterPanel],
  changeDetection: ChangeDetectionStrategy.OnPush,
  templateUrl: './identities.html',
})
export class Identities {
  private readonly api = inject(AdminApi);
  private readonly route = inject(ActivatedRoute);
  private readonly router = inject(Router);
  protected readonly auth = inject(AuthService);
  private readonly kyc = inject(KycActions);

  protected readonly queue = this.route.snapshot.data['queue'] === true;
  protected readonly canDecide = computed(() => this.auth.can('identity.kyc.approve'));
  private readonly params = toSignal(this.route.queryParamMap, { requireSync: true });
  protected readonly query = computed<IdentityQuery>(() => {
    const p = this.params();
    return {
      search: p.get('search') ?? undefined,
      kyc_status: this.queue ? 'PENDING' : ((p.get('kyc_status') as IdentityQuery['kyc_status']) ?? undefined),
      account_status: (p.get('account_status') as IdentityQuery['account_status']) ?? undefined,
      from: p.get('from') ?? undefined,
      to: p.get('to') ?? undefined,
      page: Number(p.get('page') ?? 1),
      per_page: 20,
    };
  });
  protected readonly res = new Resource(() => this.api.identities(this.query()));
  protected filters = { search: '', kyc_status: '', account_status: '', from: '', to: '' };

  protected activeFilters(): number {
    return Object.values(this.filters).filter(v => String(v).trim() !== '').length;
  }

  constructor() {
    this.route.queryParamMap.subscribe(p => {
      this.filters = { search: p.get('search') ?? '', kyc_status: p.get('kyc_status') ?? '', account_status: p.get('account_status') ?? '', from: p.get('from') ?? '', to: p.get('to') ?? '' };
      this.res.load();
    });
  }

  apply(): void {
    const f = this.filters;
    void this.router.navigate([], { queryParams: { search: f.search.trim() || null, kyc_status: f.kyc_status || null, account_status: f.account_status || null, from: f.from || null, to: f.to || null, page: null } });
  }

  reset(): void {
    void this.router.navigate([], { queryParams: {} });
  }

  page(n: number): void {
    void this.router.navigate([], { queryParams: { page: n }, queryParamsHandling: 'merge' });
  }

  async approve(p: AdminIdentityListItem): Promise<void> {
    if (await this.kyc.approve(p)) {
      this.res.load();
    }
  }

  async reject(p: AdminIdentityListItem): Promise<void> {
    if (await this.kyc.reject(p)) {
      this.res.load();
    }
  }
}
