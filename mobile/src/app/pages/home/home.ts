import { ChangeDetectionStrategy, Component, inject, signal } from '@angular/core';
import { Router, RouterLink } from '@angular/router';
import { IonContent, IonRefresher, IonRefresherContent } from '@ionic/angular/standalone';
import { firstValueFrom } from 'rxjs';
import { MemberApi } from '../../core/api/member-api';
import type { BoardContributionListItem } from '../../core/api/types';
import { AuthService } from '../../core/auth/auth.service';
import { TopBar } from '../../core/layout/top-bar';
import { UnreadService } from '../../core/layout/unread.service';
import { CachedDashboard, DashboardCache } from '../../core/native/dashboard-cache';
import { PushService } from '../../core/native/push.service';
import { apiFailure } from '../../core/ui/api-error';
import { LevelBadge } from '../../core/ui/level-badge';
import { notificationLink } from '../../core/ui/notification-link';
import { NairaPipe, WhenPipe } from '../../core/ui/pipes';
import { EmptyState, ErrorState, Skeleton } from '../../core/ui/states';
import { StatusChip } from '../../core/ui/status-chip';
import { ApiFailure } from '../../core/ui/api-error';

/** The hero shows the "most active" BC: ACTIVE at the highest level, else the newest (display choice only). */
export function mostActive(list: BoardContributionListItem[]): BoardContributionListItem | null {
  const rank = (b: BoardContributionListItem) => Number(b.CurrentLevel.slice(1));
  const active = list.filter(b => b.Status === 'ACTIVE');
  return active.length ? active.reduce((best, b) => (rank(b) > rank(best) ? b : best)) : (list[0] ?? null);
}

/**
 * Home (Mobile PRD §5.2): greeting + KYC banner, Position hero (badge ≥ 88 px, BoardName, Contribution + Reinsertion chips,
 * partners under, View tree), quick stats 2×2, recent activity (last 5), pull-to-refresh.
 * Every successful load is cached (secure storage); when the network fails, the last dashboard stays on screen read-only
 * with the offline banner (§4.4).
 */
@Component({
  selector: 'app-home',
  imports: [IonContent, IonRefresher, IonRefresherContent, RouterLink, TopBar, LevelBadge, StatusChip, NairaPipe, WhenPipe, Skeleton, ErrorState, EmptyState],
  changeDetection: ChangeDetectionStrategy.OnPush,
  templateUrl: './home.html',
})
export class Home {
  private readonly api = inject(MemberApi);
  private readonly cache = inject(DashboardCache);
  private readonly unread = inject(UnreadService);
  private readonly push = inject(PushService);
  private readonly router = inject(Router);
  readonly auth = inject(AuthService);
  readonly link = notificationLink;
  readonly data = signal<CachedDashboard | null>(null);
  readonly stale = signal(false);
  readonly loading = signal(true);
  readonly error = signal<ApiFailure | null>(null);
  readonly kycDismissed = signal(false);

  constructor() {
    this.push.onForeground = () => void this.load();
    void this.load();
  }

  async load(): Promise<void> {
    this.error.set(null);
    try {
      const [me, boards, active, notes] = await Promise.all([
        this.auth.reloadMe(),
        firstValueFrom(this.api.boards({ per_page: 100 })),
        firstValueFrom(this.api.boards({ status: 'ACTIVE', per_page: 1 })),
        firstValueFrom(this.api.notifications({ per_page: 5 })),
      ]);
      const hero = mostActive(boards.data);
      const heroStatus = hero ? await firstValueFrom(this.api.boardStatus(hero.Uuid)) : null;
      const d = { me, boards: boards.data, heroStatus, activeCount: active.meta.total, recent: notes.data };
      this.data.set({ ...d, savedAt: new Date().toISOString() });
      this.stale.set(false);
      this.unread.count.set(notes.meta.unread);
      void this.cache.save(d);
    } catch (e) {
      const f = apiFailure(e);
      const cached = this.data() ?? (await this.cache.load());
      if (f.network && cached) {
        this.data.set(cached);          // last known dashboard, read-only
        this.stale.set(true);
      } else {
        this.error.set(f);
      }
    } finally {
      this.loading.set(false);
    }
  }

  async refresh(ev: CustomEvent): Promise<void> {
    await this.load();
    (ev.target as HTMLIonRefresherElement).complete();
  }

  hero(d: CachedDashboard): BoardContributionListItem | null {
    return mostActive(d.boards);
  }

  viewTree(uuid: string): void {
    void this.router.navigate(['/tabs/boards', uuid], { queryParams: { segment: 'tree' } });
  }
}
