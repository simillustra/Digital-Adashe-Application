import { Injectable, inject } from '@angular/core';
import type { BoardContributionListItem, BoardContributionStatus, Me, MemberNotification } from '../api/types';
import { SecureStore } from './secure-store';

/** The last dashboard the server returned (Mobile PRD §4.4: Personal Identity summary + BC list), shown read-only offline. */
export interface CachedDashboard {
  me: Me;
  boards: BoardContributionListItem[];
  heroStatus: BoardContributionStatus | null;
  activeCount: number;
  recent: MemberNotification[];
  savedAt: string;
}

/** Kept in secure storage (it is the member's financial summary) and removed on logout. */
@Injectable({ providedIn: 'root' })
export class DashboardCache {
  private readonly store = inject(SecureStore);

  async save(d: Omit<CachedDashboard, 'savedAt'>): Promise<void> {
    await this.store.set('dashboardCache', { ...d, savedAt: new Date().toISOString() }).catch(() => undefined);
  }

  async load(): Promise<CachedDashboard | null> {
    return this.store.get<CachedDashboard>('dashboardCache').catch(() => null);
  }
}
