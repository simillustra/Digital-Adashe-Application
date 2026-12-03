import { Injectable, inject, signal } from '@angular/core';
import { firstValueFrom } from 'rxjs';
import { MemberApi } from '../api/member-api';

/** Unread notification count for the bell badge (GET /me/notifications meta.unread — counted by the server). */
@Injectable({ providedIn: 'root' })
export class UnreadService {
  private readonly api = inject(MemberApi);
  readonly count = signal(0);

  async refresh(): Promise<void> {
    try {
      const r = await firstValueFrom(this.api.notifications({ per_page: 1 }));
      this.count.set(r.meta.unread);
    } catch {
      /* the badge is a hint; a failed refresh keeps the last value */
    }
  }
}
