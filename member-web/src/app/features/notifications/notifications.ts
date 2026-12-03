import { ChangeDetectionStrategy, Component, inject, signal } from '@angular/core';
import { Router } from '@angular/router';
import { firstValueFrom } from 'rxjs';
import { MemberApi } from '../../core/api/member-api';
import type { MemberNotification, NotificationsResponse } from '../../core/api/types';
import { UnreadService } from '../../core/layout/unread.service';
import { Animate } from '../../core/ui/motion';
import { PageHeader } from '../../core/ui/page-header';
import { WhenPipe } from '../../core/ui/pipes';
import { Resource } from '../../core/ui/resource';
import { EmptyState, ErrorState, Pager, Skeleton } from '../../core/ui/states';
import { SwalService } from '../../core/ui/swal.service';
import { notificationLink } from './notification-link';

/** Notifications (Web PRD §7.8): chronological, unread highlighted, mark one / mark all read, click → related screen. */
@Component({
  selector: 'app-notifications',
  imports: [PageHeader, WhenPipe, Animate, Skeleton, ErrorState, EmptyState, Pager],
  changeDetection: ChangeDetectionStrategy.OnPush,
  templateUrl: './notifications.html',
})
export class Notifications {
  private readonly api = inject(MemberApi);
  private readonly router = inject(Router);
  private readonly swal = inject(SwalService);
  private readonly unread = inject(UnreadService);
  readonly page = signal(1);
  readonly unreadOnly = signal(false);
  readonly busy = signal(false);
  readonly list = new Resource<NotificationsResponse>(() =>
    this.api.notifications({ page: this.page(), per_page: 20, unread_only: this.unreadOnly() || undefined }));

  constructor() {
    this.list.load();
  }

  setUnreadOnly(v: boolean): void {
    this.unreadOnly.set(v);
    this.page.set(1);
    this.list.load();
  }

  goPage(p: number): void {
    this.page.set(p);
    this.list.load();
  }

  async open(n: MemberNotification): Promise<void> {
    if (!n.IsRead) {
      await this.markRead(n, false);
    }
    await this.router.navigateByUrl(notificationLink(n.TemplateKey));
  }

  async markRead(n: MemberNotification, reload = true): Promise<void> {
    try {
      await firstValueFrom(this.api.markRead(n.Id));
    } catch {
      return;   // the interceptor already showed the error
    }
    void this.unread.refresh();
    if (reload) {
      this.list.load();
    }
  }

  async markAll(): Promise<void> {
    this.busy.set(true);
    try {
      const n = await firstValueFrom(this.api.markAllRead());
      void this.unread.refresh();
      this.list.load();
      await this.swal.toast(n === 1 ? '1 notification marked read' : `${n} notifications marked read`);
    } catch {
      /* shown by the interceptor */
    } finally {
      this.busy.set(false);
    }
  }
}
