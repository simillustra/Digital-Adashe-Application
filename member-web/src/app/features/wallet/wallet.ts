import { ChangeDetectionStrategy, Component, computed, effect, inject, input, untracked } from '@angular/core';
import { Router, RouterLink } from '@angular/router';
import { MemberApi } from '../../core/api/member-api';
import type { Paged, Wallet as WalletSummary, WalletTransaction, WalletTransactionType } from '../../core/api/types';
import { Animate } from '../../core/ui/motion';
import { PageHeader } from '../../core/ui/page-header';
import { HumanizePipe, NairaPipe, WhenPipe } from '../../core/ui/pipes';
import { Resource } from '../../core/ui/resource';
import { EmptyState, ErrorState, Pager, Skeleton } from '../../core/ui/states';

/** Wallet (Web PRD §7.6; addendum §3.4): large balance, transactions filterable by type; table ≥ 768, cards below. */
@Component({
  selector: 'app-wallet',
  imports: [RouterLink, PageHeader, NairaPipe, WhenPipe, HumanizePipe, Animate, Skeleton, ErrorState, EmptyState, Pager],
  changeDetection: ChangeDetectionStrategy.OnPush,
  templateUrl: './wallet.html',
})
export class Wallet {
  private readonly api = inject(MemberApi);
  private readonly router = inject(Router);
  readonly type = input<string>('');
  readonly page = input<string>('1');
  readonly types: { label: string; value: '' | WalletTransactionType }[] = [
    { label: 'All', value: '' }, { label: 'Payout credits', value: 'PAYOUT_CREDIT' }, { label: 'Withdrawals', value: 'WITHDRAWAL' },
    { label: 'Benefit debits', value: 'BENEFIT_DEBIT' }, { label: 'Adjustments', value: 'ADJUSTMENT' },
  ];
  readonly current = computed(() => (this.type() || '').toUpperCase() as '' | WalletTransactionType);
  readonly wallet = new Resource<WalletSummary>(() => this.api.wallet());
  readonly tx = new Resource<Paged<WalletTransaction>>(() =>
    this.api.transactions({ type: this.current() || undefined, page: Number(this.page()) || 1, per_page: 20 }));

  constructor() {
    this.wallet.load();
    effect(() => {
      this.current();
      this.page();
      untracked(() => this.tx.load());
    });
  }

  setType(v: string): void {
    void this.router.navigate([], { queryParams: { type: v || null, page: null }, queryParamsHandling: 'merge', replaceUrl: true });
  }

  goPage(p: number): void {
    void this.router.navigate([], { queryParams: { page: p }, queryParamsHandling: 'merge' });
  }
}
