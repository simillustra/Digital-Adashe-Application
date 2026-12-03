import { ChangeDetectionStrategy, Component, computed, effect, inject, input, signal, untracked } from '@angular/core';
import { RouterLink } from '@angular/router';
import { IonContent, IonLabel, IonSegment, IonSegmentButton } from '@ionic/angular/standalone';
import { forkJoin } from 'rxjs';
import { MemberApi } from '../../core/api/member-api';
import type { BoardContribution, BoardContributionStatus, HistoryEvent, ReferralsResponse } from '../../core/api/types';
import { TopBar } from '../../core/layout/top-bar';
import { Feedback } from '../../core/native/feedback.service';
import { BoardTree } from '../../core/tree/board-tree';
import { LevelBadge } from '../../core/ui/level-badge';
import { DayPipe, HumanizePipe, NairaPipe, WhenPipe } from '../../core/ui/pipes';
import { Resource } from '../../core/ui/resource';
import { EmptyState, ErrorState, Skeleton } from '../../core/ui/states';
import { StatusChip } from '../../core/ui/status-chip';

type Segment = 'overview' | 'tree' | 'history' | 'referrals';
const EVENT_UI: Record<string, { icon: string; title: (e: HistoryEvent) => string }> = {
  CREATED: { icon: 'mdi-flag-variant', title: () => 'Board Contribution created' },
  LEVEL_ADVANCED: { icon: 'mdi-stairs-up', title: e => `Advanced ${e.From} → ${e.To}` },
  PAYOUT_CALCULATED: { icon: 'mdi-calculator-variant-outline', title: e => `${e.Level} payout calculated${e.IsReferralBonus ? ' (referral bonus)' : ''}` },
  PAYOUT_PAID: { icon: 'mdi-cash-check', title: e => `${e.Level} payout paid` },
  REINSERTED: { icon: 'mdi-sync', title: () => 'Completed and reinserted' },
};

/** Board detail (Mobile PRD §5.4): header badge + chips; segments Overview · Tree · History · Referrals. */
@Component({
  selector: 'app-board-detail',
  imports: [IonContent, IonSegment, IonSegmentButton, IonLabel, RouterLink, TopBar, LevelBadge, StatusChip, BoardTree, NairaPipe, WhenPipe, DayPipe, HumanizePipe,
    Skeleton, ErrorState, EmptyState],
  changeDetection: ChangeDetectionStrategy.OnPush,
  templateUrl: './board-detail.html',
})
export class BoardDetail {
  private readonly api = inject(MemberApi);
  readonly feedback = inject(Feedback);
  readonly uuid = input.required<string>();
  /** ?segment=tree (Home "View tree", deep links) */
  readonly segment = input<string>('');
  readonly active = signal<Segment>('overview');
  readonly eventUi = EVENT_UI;
  readonly board = new Resource<{ bc: BoardContribution; status: BoardContributionStatus }>(() =>
    forkJoin({ bc: this.api.board(this.uuid()), status: this.api.boardStatus(this.uuid()) }));
  readonly history = new Resource<HistoryEvent[]>(() => this.api.history(this.uuid()));
  readonly referrals = new Resource<ReferralsResponse>(() => this.api.referrals(this.uuid()));
  readonly payouts = computed(() => (this.history.data() ?? []).filter(e => e.Event === 'PAYOUT_CALCULATED')
    .map(e => ({ ...e, paid: (this.history.data() ?? []).some(p => p.Event === 'PAYOUT_PAID' && p.PayoutUuid === e.PayoutUuid) })));

  constructor() {
    effect(() => {
      this.uuid();
      const s = this.segment();
      untracked(() => {
        if (['overview', 'tree', 'history', 'referrals'].includes(s)) {
          this.active.set(s as Segment);
        }
        this.board.load();
        this.history.load();
        this.referrals.load();
      });
    });
  }

  select(v: unknown): void {
    this.feedback.selection();
    this.active.set(v as Segment);
  }
}
