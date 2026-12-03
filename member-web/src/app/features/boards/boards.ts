import { ChangeDetectionStrategy, Component, computed, effect, inject, input, untracked } from '@angular/core';
import { Router, RouterLink } from '@angular/router';
import { MemberApi } from '../../core/api/member-api';
import type { BcStatus, BoardContributionListItem, Paged } from '../../core/api/types';
import { CopyButton } from '../../core/ui/copy-button';
import { LevelBadge } from '../../core/ui/level-badge';
import { Animate } from '../../core/ui/motion';
import { PageHeader } from '../../core/ui/page-header';
import { Resource } from '../../core/ui/resource';
import { EmptyState, ErrorState, Pager, Skeleton } from '../../core/ui/states';
import { StatusChip } from '../../core/ui/status-chip';
import { CreateBoard } from './create-board';

/** My Boards (Web PRD §7.4; addendum §3.2): rich cards, Active / Reinserted / All chips, FAB on mobile. */
@Component({
  selector: 'app-boards',
  imports: [RouterLink, PageHeader, LevelBadge, StatusChip, CopyButton, Animate, Skeleton, ErrorState, EmptyState, Pager],
  changeDetection: ChangeDetectionStrategy.OnPush,
  templateUrl: './boards.html',
})
export class Boards {
  private readonly api = inject(MemberApi);
  private readonly router = inject(Router);
  private readonly create = inject(CreateBoard);
  /** query params (withComponentInputBinding) */
  readonly status = input<string>('');
  readonly page = input<string>('1');
  readonly filters: { label: string; value: '' | BcStatus; testid: string }[] = [
    { label: 'Active', value: 'ACTIVE', testid: 'filter-active' },
    { label: 'Reinserted', value: 'REINSERTED', testid: 'filter-reinserted' },
    { label: 'All', value: '', testid: 'filter-all' },
  ];
  readonly current = computed(() => (this.status() || '').toUpperCase() as '' | BcStatus);
  readonly boards = new Resource<Paged<BoardContributionListItem>>(() =>
    this.api.boards({ status: this.current() || undefined, page: Number(this.page()) || 1, per_page: 20 }));

  constructor() {
    // (re)load whenever the filter or page in the URL changes
    effect(() => {
      this.current();
      this.page();
      untracked(() => this.boards.load());
    });
  }

  setFilter(value: string): void {
    void this.router.navigate([], { queryParams: { status: value || null, page: null }, queryParamsHandling: 'merge', replaceUrl: true });
  }

  goPage(p: number): void {
    void this.router.navigate([], { queryParams: { page: p }, queryParamsHandling: 'merge' });
  }

  async createBoard(): Promise<void> {
    if (await this.create.open()) {
      this.boards.load();
    }
  }
}
