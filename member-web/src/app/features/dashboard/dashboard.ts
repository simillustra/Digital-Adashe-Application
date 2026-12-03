import { ChangeDetectionStrategy, Component, computed, inject } from '@angular/core';
import { RouterLink } from '@angular/router';
import { Observable, forkJoin, map, of, switchMap } from 'rxjs';
import { MemberApi } from '../../core/api/member-api';
import type { BoardContributionListItem, BoardContributionStatus, MemberNotification } from '../../core/api/types';
import { AuthService } from '../../core/auth/auth.service';
import { LevelBadge } from '../../core/ui/level-badge';
import { Animate } from '../../core/ui/motion';
import { NairaPipe, WhenPipe } from '../../core/ui/pipes';
import { Resource } from '../../core/ui/resource';
import { StatCard } from '../../core/ui/stat-card';
import { EmptyState, ErrorState, Skeleton } from '../../core/ui/states';
import { StatusChip } from '../../core/ui/status-chip';
import { CreateBoard } from '../boards/create-board';
import { notificationLink } from '../notifications/notification-link';

/**
 * The hero shows the "most active" BC (Web PRD §7.3): an ACTIVE one at the highest level (newest first on a tie);
 * if none is ACTIVE, the newest. Display choice only — levels and statuses are the server's.
 */
export function mostActive(list: BoardContributionListItem[]): BoardContributionListItem | null {
  const rank = (b: BoardContributionListItem) => Number(b.CurrentLevel.slice(1));
  const active = list.filter(b => b.Status === 'ACTIVE');
  if (active.length) {
    return active.reduce((best, b) => (rank(b) > rank(best) ? b : best));
  }
  return list[0] ?? null;
}

interface DashboardData {
  hero: BoardContributionListItem | null;
  heroStatus: BoardContributionStatus | null;
  activeCount: number;
  boardCount: number;
  recent: MemberNotification[];
}

@Component({
  selector: 'app-dashboard',
  imports: [RouterLink, LevelBadge, StatusChip, StatCard, NairaPipe, WhenPipe, Animate, Skeleton, ErrorState, EmptyState],
  changeDetection: ChangeDetectionStrategy.OnPush,
  templateUrl: './dashboard.html',
})
export class Dashboard {
  private readonly api = inject(MemberApi);
  private readonly create = inject(CreateBoard);
  readonly auth = inject(AuthService);
  readonly link = notificationLink;
  readonly me = this.auth.me;
  readonly kyc = computed(() => this.me()?.KycStatus);

  readonly data = new Resource<DashboardData>(() =>
    forkJoin({
      boards: this.api.boards({ per_page: 100 }),
      active: this.api.boards({ status: 'ACTIVE', per_page: 1 }),
      notes: this.api.notifications({ per_page: 5 }),
    }).pipe(
      switchMap(({ boards, active, notes }) => {
        const hero = mostActive(boards.data);
        const status$: Observable<BoardContributionStatus | null> = hero ? this.api.boardStatus(hero.Uuid) : of(null);
        return status$.pipe(map((heroStatus): DashboardData => ({
          hero, heroStatus, activeCount: active.meta.total, boardCount: boards.meta.total, recent: notes.data,
        })));
      }),
    ));

  constructor() {
    void this.auth.reloadMe();
    this.data.load();
  }

  async createBoard(): Promise<void> {
    if (await this.create.open()) {
      this.data.load();
    }
  }
}
