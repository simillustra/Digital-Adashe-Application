import { ChangeDetectionStrategy, Component, inject, signal } from '@angular/core';
import { RouterLink } from '@angular/router';
import { IonContent, IonFab, IonFabButton, IonRefresher, IonRefresherContent } from '@ionic/angular/standalone';
import { MemberApi } from '../../core/api/member-api';
import type { BcStatus, BoardContributionListItem, Paged } from '../../core/api/types';
import { TopBar } from '../../core/layout/top-bar';
import { Feedback } from '../../core/native/feedback.service';
import { CreateBoard } from '../../core/ui/create-board';
import { LevelBadge } from '../../core/ui/level-badge';
import { Resource } from '../../core/ui/resource';
import { EmptyState, ErrorState, Skeleton } from '../../core/ui/states';
import { StatusChip } from '../../core/ui/status-chip';

/** Boards (Mobile PRD §5.3): filter chips, a card per BC with copy / share referral, FAB to create, pull-to-refresh. */
@Component({
  selector: 'app-boards',
  imports: [IonContent, IonFab, IonFabButton, IonRefresher, IonRefresherContent, RouterLink, TopBar, LevelBadge, StatusChip, Skeleton, ErrorState, EmptyState],
  changeDetection: ChangeDetectionStrategy.OnPush,
  templateUrl: './boards.html',
})
export class Boards {
  private readonly api = inject(MemberApi);
  private readonly create = inject(CreateBoard);
  readonly feedback = inject(Feedback);
  readonly filters: { label: string; value: '' | BcStatus }[] = [
    { label: 'Active', value: 'ACTIVE' }, { label: 'Reinserted', value: 'REINSERTED' }, { label: 'All', value: '' }];
  readonly status = signal<'' | BcStatus>('');
  readonly boards = new Resource<Paged<BoardContributionListItem>>(() => this.api.boards({ status: this.status() || undefined, per_page: 100 }));

  constructor() {
    this.boards.load();
  }

  setFilter(v: '' | BcStatus): void {
    this.feedback.selection();
    this.status.set(v);
    this.boards.load();
  }

  async refresh(ev: CustomEvent): Promise<void> {
    this.boards.load();
    const done = () => (this.boards.loading() || this.boards.refreshing() ? setTimeout(done, 100) : (ev.target as HTMLIonRefresherElement).complete());
    done();
  }

  async createBoard(): Promise<void> {
    if (await this.create.open()) {
      this.boards.load();
    }
  }
}
