import { ChangeDetectionStrategy, Component, computed, effect, inject, input, untracked } from '@angular/core';
import { Router, RouterLink } from '@angular/router';
import { forkJoin } from 'rxjs';
import { MemberApi } from '../../core/api/member-api';
import type { BoardContribution, BoardContributionStatus, HistoryEvent, ReferralsResponse } from '../../core/api/types';
import { BoardTree } from '../../core/tree/board-tree';
import { CopyButton } from '../../core/ui/copy-button';
import { LevelBadge } from '../../core/ui/level-badge';
import { Animate } from '../../core/ui/motion';
import { PageHeader } from '../../core/ui/page-header';
import { DayPipe, HumanizePipe, NairaPipe, WhenPipe } from '../../core/ui/pipes';
import { Resource } from '../../core/ui/resource';
import { EmptyState, ErrorState, Skeleton } from '../../core/ui/states';
import { StatusChip } from '../../core/ui/status-chip';

export type Tab = 'overview' | 'tree' | 'history' | 'referrals';
const TABS: { id: Tab; label: string; icon: string }[] = [
  { id: 'overview', label: 'Overview', icon: 'mdi-information-outline' },
  { id: 'tree', label: 'Tree', icon: 'mdi-family-tree' },
  { id: 'history', label: 'History', icon: 'mdi-timeline-clock-outline' },
  { id: 'referrals', label: 'Referrals', icon: 'mdi-account-multiple-plus-outline' },
];

const EVENT_UI: Record<string, { icon: string; title: (e: HistoryEvent) => string }> = {
  CREATED: { icon: 'mdi-flag-variant', title: () => 'Board Contribution created' },
  LEVEL_ADVANCED: { icon: 'mdi-stairs-up', title: e => `Advanced ${e.From} → ${e.To}` },
  PAYOUT_CALCULATED: { icon: 'mdi-calculator-variant-outline', title: e => `${e.Level} payout calculated${e.IsReferralBonus ? ' (referral bonus)' : ''}` },
  PAYOUT_PAID: { icon: 'mdi-cash-check', title: e => `${e.Level} payout paid` },
  REINSERTED: { icon: 'mdi-sync', title: () => 'Completed and reinserted into a new cycle' },
};

/** Board detail (Web PRD §7.5): header with badge + chips, breadcrumbs, back, tabs Overview | Tree | History | Referrals. */
@Component({
  selector: 'app-board-detail',
  imports: [RouterLink, PageHeader, LevelBadge, StatusChip, CopyButton, BoardTree, NairaPipe, WhenPipe, DayPipe, HumanizePipe, Animate,
    Skeleton, ErrorState, EmptyState],
  changeDetection: ChangeDetectionStrategy.OnPush,
  templateUrl: './board-detail.html',
})
export class BoardDetail {
  private readonly api = inject(MemberApi);
  private readonly router = inject(Router);
  readonly uuid = input.required<string>();
  readonly tab = input<string>('overview');
  readonly tabs = TABS;
  readonly eventUi = EVENT_UI;
  readonly active = computed<Tab>(() => (TABS.some(t => t.id === this.tab()) ? this.tab() : 'overview') as Tab);
  readonly activeLabel = computed(() => TABS.find(t => t.id === this.active())!.label);
  readonly canShare = typeof navigator !== 'undefined' && typeof navigator.share === 'function';

  readonly board = new Resource<{ bc: BoardContribution; status: BoardContributionStatus }>(() =>
    forkJoin({ bc: this.api.board(this.uuid()), status: this.api.boardStatus(this.uuid()) }));
  readonly history = new Resource<HistoryEvent[]>(() => this.api.history(this.uuid()));
  readonly referrals = new Resource<ReferralsResponse>(() => this.api.referrals(this.uuid()));
  readonly payouts = computed(() => (this.history.data() ?? []).filter(e => e.Event === 'PAYOUT_CALCULATED')
    .map(e => ({ ...e, paid: (this.history.data() ?? []).some(p => p.Event === 'PAYOUT_PAID' && p.PayoutUuid === e.PayoutUuid) })));

  constructor() {
    effect(() => {
      this.uuid();
      untracked(() => {
        this.board.load();
        this.history.load();
        this.referrals.load();
      });
    });
  }

  select(t: Tab): void {
    void this.router.navigate([], { queryParams: { tab: t }, queryParamsHandling: 'merge', replaceUrl: true });
  }

  /** Arrow keys move between tabs (WAI-ARIA tabs pattern). */
  onTabKey(e: KeyboardEvent): void {
    const i = TABS.findIndex(t => t.id === this.active());
    const next = e.key === 'ArrowRight' ? (i + 1) % TABS.length : e.key === 'ArrowLeft' ? (i - 1 + TABS.length) % TABS.length : -1;
    if (next >= 0) {
      e.preventDefault();
      this.select(TABS[next].id);
      setTimeout(() => (document.getElementById(`tab-${TABS[next].id}`) as HTMLElement | null)?.focus());
    }
  }

  async share(code: string): Promise<void> {
    try {
      await navigator.share({ title: 'Join me on Digital Adashe', text: `Use my referral code ${code} when you create your Board Contribution.` });
    } catch {
      /* cancelled */
    }
  }

  short(uuid: string): string {
    return 'BC-' + uuid.slice(0, 6).toUpperCase();
  }

  retry(): void {
    this.board.load();
    this.history.load();
    this.referrals.load();
  }
}
