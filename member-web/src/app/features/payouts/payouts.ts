import { ChangeDetectionStrategy, Component, computed, effect, inject, input, untracked } from '@angular/core';
import { Router, RouterLink } from '@angular/router';
import { MemberApi } from '../../core/api/member-api';
import type { Paged, Payout, PayoutStatus } from '../../core/api/types';
import { Animate } from '../../core/ui/motion';
import { PageHeader } from '../../core/ui/page-header';
import { NairaPipe, WhenPipe } from '../../core/ui/pipes';
import { Resource } from '../../core/ui/resource';
import { EmptyState, ErrorState, Pager, Skeleton } from '../../core/ui/states';
import { StatusChip } from '../../core/ui/status-chip';

/** Payouts (Web PRD §7.6): every payout ledger entry with status badges; table ≥ 768 px, cards below (amount large). */
@Component({
  selector: 'app-payouts',
  imports: [RouterLink, PageHeader, StatusChip, NairaPipe, WhenPipe, Animate, Skeleton, ErrorState, EmptyState, Pager],
  changeDetection: ChangeDetectionStrategy.OnPush,
  templateUrl: './payouts.html',
})
export class Payouts {
  private readonly api = inject(MemberApi);
  private readonly router = inject(Router);
  readonly status = input<string>('');
  readonly page = input<string>('1');
  readonly statuses: { label: string; value: '' | PayoutStatus }[] = [
    { label: 'All', value: '' }, { label: 'Calculated', value: 'CALCULATED' }, { label: 'Ready', value: 'READY' },
    { label: 'Paid', value: 'PAID' }, { label: 'Failed', value: 'FAILED' },
  ];
  readonly current = computed(() => (this.status() || '').toUpperCase() as '' | PayoutStatus);
  readonly payouts = new Resource<Paged<Payout>>(() =>
    this.api.payouts({ status: this.current() || undefined, page: Number(this.page()) || 1, per_page: 20 }));

  constructor() {
    effect(() => {
      this.current();
      this.page();
      untracked(() => this.payouts.load());
    });
  }

  setStatus(v: string): void {
    void this.router.navigate([], { queryParams: { status: v || null, page: null }, queryParamsHandling: 'merge', replaceUrl: true });
  }

  goPage(p: number): void {
    void this.router.navigate([], { queryParams: { page: p }, queryParamsHandling: 'merge' });
  }
}
