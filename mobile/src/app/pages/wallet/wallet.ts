import { ChangeDetectionStrategy, Component, inject, signal } from '@angular/core';
import { RouterLink } from '@angular/router';
import { IonContent, IonLabel, IonRefresher, IonRefresherContent, IonSegment, IonSegmentButton } from '@ionic/angular/standalone';
import { MemberApi } from '../../core/api/member-api';
import type { Paged, Payout, Wallet as WalletSummary, WalletTransaction } from '../../core/api/types';
import { TopBar } from '../../core/layout/top-bar';
import { Feedback } from '../../core/native/feedback.service';
import { HumanizePipe, NairaPipe, WhenPipe } from '../../core/ui/pipes';
import { Resource } from '../../core/ui/resource';
import { EmptyState, ErrorState, Skeleton } from '../../core/ui/states';
import { StatusChip } from '../../core/ui/status-chip';

type View = 'all' | 'payouts' | 'other';

/** Wallet (Mobile PRD §5.5): large balance, segment All · Payouts · Other, transactions as cards, pull-to-refresh. Read-only. */
@Component({
  selector: 'app-wallet',
  imports: [IonContent, IonSegment, IonSegmentButton, IonLabel, IonRefresher, IonRefresherContent, RouterLink, TopBar, NairaPipe, WhenPipe, HumanizePipe,
    StatusChip, Skeleton, ErrorState, EmptyState],
  changeDetection: ChangeDetectionStrategy.OnPush,
  templateUrl: './wallet.html',
})
export class Wallet {
  private readonly api = inject(MemberApi);
  private readonly feedback = inject(Feedback);
  readonly view = signal<View>('all');
  readonly wallet = new Resource<WalletSummary>(() => this.api.wallet());
  readonly tx = new Resource<Paged<WalletTransaction>>(() => this.api.transactions({ per_page: 50 }));
  readonly payouts = new Resource<Paged<Payout>>(() => this.api.payouts({ per_page: 50 }));

  constructor() {
    this.reload();
  }

  reload(): void {
    this.wallet.load();
    this.tx.load();
    this.payouts.load();
  }

  select(v: unknown): void {
    this.feedback.selection();
    this.view.set(v as View);
  }

  other(list: WalletTransaction[]): WalletTransaction[] {
    return list.filter(t => t.Type !== 'PAYOUT_CREDIT');
  }

  async refresh(ev: CustomEvent): Promise<void> {
    this.reload();
    const done = () => (this.wallet.loading() || this.wallet.refreshing() ? setTimeout(done, 100) : (ev.target as HTMLIonRefresherElement).complete());
    done();
  }
}
