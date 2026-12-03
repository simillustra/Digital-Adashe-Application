import { ChangeDetectionStrategy, Component, inject, signal } from '@angular/core';
import { Router } from '@angular/router';
import { IonContent, IonInfiniteScroll, IonInfiniteScrollContent, IonRefresher, IonRefresherContent } from '@ionic/angular/standalone';
import { firstValueFrom } from 'rxjs';
import { MemberApi } from '../../core/api/member-api';
import type { MemberNotification } from '../../core/api/types';
import { TopBar } from '../../core/layout/top-bar';
import { UnreadService } from '../../core/layout/unread.service';
import { apiFailure, ApiFailure } from '../../core/ui/api-error';
import { notificationLink } from '../../core/ui/notification-link';
import { WhenPipe } from '../../core/ui/pipes';
import { EmptyState, ErrorState, Skeleton } from '../../core/ui/states';
import { SwalService } from '../../core/ui/swal.service';

/** Notifications: newest first, unread highlighted, tap → mark read + related screen, mark all read, infinite scroll. */
@Component({
  selector: 'app-notifications',
  imports: [IonContent, IonRefresher, IonRefresherContent, IonInfiniteScroll, IonInfiniteScrollContent, TopBar, WhenPipe, Skeleton, ErrorState, EmptyState],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `<app-top-bar title="Notifications" back="/tabs/profile" [bell]="false" />
  <ion-content class="app-page">
    <ion-refresher slot="fixed" (ionRefresh)="refresh($event)"><ion-refresher-content /></ion-refresher>
    <div class="app-pad">
      <div class="app-row app-row-flat"><span class="app-row-main app-muted app-small">{{ unread.count() }} unread</span>
        <button type="button" class="app-btn app-btn-outline app-btn-sm" (click)="markAll()" [disabled]="!unread.count()" data-testid="mark-all">Mark all read</button></div>
      @if (loading()) { <app-skeleton [rows]="4" [height]="64" /> }
      @else if (error()) { <app-error-state [failure]="error()" (retry)="load(true)" /> }
      @else if (!items().length) { <app-empty-state icon="mdi-bell-sleep-outline" title="No notifications" message="Updates about your boards, payouts and verification appear here." /> }
      <ul class="app-cards" data-testid="notification-list">
        @for (n of items(); track n.Id) {
          <li><button type="button" class="app-card app-note" [class.app-unread]="!n.IsRead" (click)="open(n)" [attr.data-testid]="'note-' + n.Id">
            <span class="app-row-main"><strong>{{ n.Title }}</strong><span class="app-small">{{ n.Body }}</span><span class="app-small app-muted">{{ n.CreatedAt | when }}</span></span>
            @if (!n.IsRead) { <span class="app-dot" aria-label="Unread"></span> }</button></li>
        }
      </ul>
      <ion-infinite-scroll (ionInfinite)="more($event)" [disabled]="!hasMore()"><ion-infinite-scroll-content /></ion-infinite-scroll>
    </div>
  </ion-content>`,
})
export class Notifications {
  private readonly api = inject(MemberApi);
  private readonly router = inject(Router);
  private readonly swal = inject(SwalService);
  readonly unread = inject(UnreadService);
  readonly items = signal<MemberNotification[]>([]);
  readonly loading = signal(true);
  readonly error = signal<ApiFailure | null>(null);
  readonly hasMore = signal(false);
  private page = 1;

  constructor() {
    void this.load(true);
  }

  async load(reset: boolean): Promise<void> {
    if (reset) {
      this.page = 1;
    }
    this.error.set(null);
    try {
      const r = await firstValueFrom(this.api.notifications({ page: this.page, per_page: 20 }));
      this.items.set(reset ? r.data : [...this.items(), ...r.data]);
      this.hasMore.set(r.meta.page < r.meta.total_pages);
      this.unread.count.set(r.meta.unread);
    } catch (e) {
      this.error.set(apiFailure(e));
    } finally {
      this.loading.set(false);
    }
  }

  async more(ev: CustomEvent): Promise<void> {
    this.page++;
    await this.load(false);
    await (ev.target as HTMLIonInfiniteScrollElement).complete();
  }

  async refresh(ev: CustomEvent): Promise<void> {
    await this.load(true);
    await (ev.target as HTMLIonRefresherElement).complete();
  }

  async open(n: MemberNotification): Promise<void> {
    if (!n.IsRead) {
      try {
        await firstValueFrom(this.api.markRead(n.Id));
        this.items.update(l => l.map(x => (x.Id === n.Id ? { ...x, IsRead: true } : x)));
        this.unread.count.update(c => Math.max(0, c - 1));
      } catch { /* shown by interceptor */ }
    }
    await this.router.navigateByUrl(notificationLink(n.TemplateKey));
  }

  async markAll(): Promise<void> {
    try {
      const n = await firstValueFrom(this.api.markAllRead());
      this.items.update(l => l.map(x => ({ ...x, IsRead: true })));
      this.unread.count.set(0);
      await this.swal.toast(n === 1 ? '1 notification marked read' : `${n} notifications marked read`);
    } catch { /* shown by interceptor */ }
  }
}
