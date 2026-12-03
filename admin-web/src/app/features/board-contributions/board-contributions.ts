import { ChangeDetectionStrategy, Component, computed, inject } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { FormsModule } from '@angular/forms';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { AdminApi } from '../../core/api/admin-api';
import type { BcQuery } from '../../core/api/types';
import { EmptyState } from '../../core/ui/empty-state';
import { FilterPanel } from '../../core/ui/filter-panel';
import { ErrorState } from '../../core/ui/error-state';
import { Pager } from '../../core/ui/pager';
import { WhenPipe } from '../../core/ui/pipes';
import { Resource } from '../../core/ui/resource';
import { Skeleton } from '../../core/ui/skeleton';
import { StatusChip } from '../../core/ui/status-chip';

/** Board Contributions list (Admin Web PRD §5.3) — GET /admin/board-contributions, filters in the URL. */
@Component({
  selector: 'da-board-contributions',
  imports: [FormsModule, RouterLink, StatusChip, EmptyState, ErrorState, Skeleton, Pager, WhenPipe, FilterPanel],
  changeDetection: ChangeDetectionStrategy.OnPush,
  templateUrl: './board-contributions.html',
})
export class BoardContributions {
  private readonly api = inject(AdminApi);
  private readonly route = inject(ActivatedRoute);
  private readonly router = inject(Router);
  protected readonly levels = ['L1', 'L2', 'L3', 'L4', 'L5', 'L6', 'L7', 'L8', 'L9'];
  protected readonly statuses = ['PENDING_PAYMENT', 'ACTIVE', 'CYCLED_OUT', 'REINSERTED', 'SUSPENDED'];
  private readonly params = toSignal(this.route.queryParamMap, { requireSync: true });
  protected readonly query = computed<BcQuery>(() => {
    const p = this.params();
    return {
      search: p.get('search') ?? undefined,
      level: (p.get('level') as BcQuery['level']) ?? undefined,
      status: (p.get('status') as BcQuery['status']) ?? undefined,
      personal_identity_id: p.get('personal_identity_id') ?? undefined,
      page: Number(p.get('page') ?? 1),
      per_page: 20,
    };
  });
  protected readonly res = new Resource(() => this.api.boardContributions(this.query()));
  protected filters = { search: '', level: '', status: '' };

  protected activeFilters(): number {
    return Object.values(this.filters).filter(v => String(v).trim() !== '').length;
  }

  constructor() {
    this.route.queryParamMap.subscribe(p => {
      this.filters = { search: p.get('search') ?? '', level: p.get('level') ?? '', status: p.get('status') ?? '' };
      this.res.load();
    });
  }

  apply(): void {
    const f = this.filters;
    void this.router.navigate([], { queryParams: { search: f.search.trim() || null, level: f.level || null, status: f.status || null, page: null }, queryParamsHandling: 'merge' });
  }

  reset(): void {
    void this.router.navigate([], { queryParams: {} });
  }

  goto(n: number): void {
    void this.router.navigate([], { queryParams: { page: n }, queryParamsHandling: 'merge' });
  }
}
