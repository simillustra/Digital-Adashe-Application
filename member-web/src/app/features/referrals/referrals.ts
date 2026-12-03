import { ChangeDetectionStrategy, Component, inject } from '@angular/core';
import { RouterLink } from '@angular/router';
import { MemberApi } from '../../core/api/member-api';
import type { BoardContributionListItem, Paged } from '../../core/api/types';
import { CopyButton } from '../../core/ui/copy-button';
import { LevelBadge } from '../../core/ui/level-badge';
import { Animate } from '../../core/ui/motion';
import { PageHeader } from '../../core/ui/page-header';
import { Resource } from '../../core/ui/resource';
import { EmptyState, ErrorState, Skeleton } from '../../core/ui/states';

/** /app/referrals (Web PRD §3.1): the referral code of each active board, to copy or share; details per board. */
@Component({
  selector: 'app-referrals',
  imports: [RouterLink, PageHeader, CopyButton, LevelBadge, Animate, Skeleton, ErrorState, EmptyState],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `<section class="app-page">
    <app-page-header title="Referrals" subtitle="Share a board's referral code. People who join with it are placed in that board's downline." />
    @if (boards.loading()) { <app-skeleton [rows]="2" [height]="88" /> }
    @else if (boards.error()) { <app-error-state [failure]="boards.error()" (retry)="boards.load()" /> }
    @else if (boards.data(); as page) {
      @if (!page.data.length) { <app-empty-state icon="mdi-account-multiple-plus-outline" title="No active board" message="Your referral codes appear here once you have an active board." /> }
      <ul class="list-unstyled app-row-cards">
        @for (b of page.data; track b.Uuid; let i = $index) {
          <li class="app-card d-flex align-items-center gap-3 flex-wrap" appAnimate="fadeInUp" [animateIndex]="i">
            <app-level-badge [level]="b.CurrentLevel" [boardName]="b.BoardName" size="sm" />
            <div class="me-auto"><div class="fw-semibold">{{ b.BoardName }} · cycle {{ b.CycleNumber }}</div>
              <a class="small" [routerLink]="['/app/boards', b.Uuid]" [queryParams]="{ tab: 'referrals' }">See who joined</a></div>
            <span class="app-code">{{ b.ReferralCode }}</span>
            <app-copy-button [text]="b.ReferralCode" what="referral code" />
          </li>
        }
      </ul>
    }
  </section>`,
})
export class Referrals {
  private readonly api = inject(MemberApi);
  readonly boards = new Resource<Paged<BoardContributionListItem>>(() => this.api.boards({ status: 'ACTIVE', per_page: 100 }));
  constructor() {
    this.boards.load();
  }
}
