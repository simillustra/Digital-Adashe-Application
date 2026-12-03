import { LowerCasePipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, inject } from '@angular/core';
import { IonContent, IonRefresher, IonRefresherContent } from '@ionic/angular/standalone';
import { MemberApi } from '../../core/api/member-api';
import type { BenefitCategory, BenefitClaim, BenefitItem, Paged } from '../../core/api/types';
import { AuthService } from '../../core/auth/auth.service';
import { TopBar } from '../../core/layout/top-bar';
import { Feedback } from '../../core/native/feedback.service';
import { NetworkService, OFFLINE_MESSAGE } from '../../core/native/network.service';
import { call } from '../../core/ui/api-error';
import { DayPipe, HumanizePipe, NairaPipe } from '../../core/ui/pipes';
import { Resource } from '../../core/ui/resource';
import { EmptyState, ErrorState, Skeleton } from '../../core/ui/states';
import { StatusChip } from '../../core/ui/status-chip';
import { SwalService, escapeHtml } from '../../core/ui/swal.service';

const CATEGORY_ICON: Record<BenefitCategory, string> = {
  FOOD: 'mdi-food-apple-outline', FMCG: 'mdi-basket-outline', ELECTRONICS: 'mdi-television', HEALTH: 'mdi-medical-bag', OTHER: 'mdi-gift-outline',
};

/** Benefits (Mobile PRD §5.6): 2-column grid, Claim → SweetAlert2 confirm → API → success haptic + toast; my claims below. */
@Component({
  selector: 'app-benefits',
  imports: [IonContent, IonRefresher, IonRefresherContent, LowerCasePipe, TopBar, StatusChip, NairaPipe, DayPipe, HumanizePipe, Skeleton, ErrorState, EmptyState],
  changeDetection: ChangeDetectionStrategy.OnPush,
  templateUrl: './benefits.html',
})
export class Benefits {
  private readonly api = inject(MemberApi);
  private readonly swal = inject(SwalService);
  private readonly feedback = inject(Feedback);
  private readonly network = inject(NetworkService);
  readonly auth = inject(AuthService);
  readonly icon = CATEGORY_ICON;
  readonly catalogue = new Resource<Paged<BenefitItem>>(() => this.api.benefits({ per_page: 100 }));
  readonly claims = new Resource<Paged<BenefitClaim>>(() => this.api.claims({ per_page: 50 }));

  constructor() {
    this.catalogue.load();
    this.claims.load();
  }

  async refresh(ev: CustomEvent): Promise<void> {
    this.catalogue.load();
    this.claims.load();
    const done = () => (this.catalogue.loading() || this.catalogue.refreshing() ? setTimeout(done, 100) : (ev.target as HTMLIonRefresherElement).complete());
    done();
  }

  async claim(item: BenefitItem): Promise<void> {
    if (!this.network.online()) {
      await this.swal.error({ status: 0, code: 'OFFLINE', message: OFFLINE_MESSAGE, fields: {}, network: true }, 'Offline');
      return;
    }
    this.feedback.light();
    const claim = await this.swal.confirm({
      title: `Claim ${item.Name}?`,
      html: `Your claim is sent to the Member Welfare team for approval.<br><small>${escapeHtml(item.Category)}${item.UnitValue !== null ? ' · indicative value ₦' + item.UnitValue.toLocaleString('en-NG') : ''}</small>`,
      confirmText: 'Yes, claim it',
      action: () => call(this.api.claimBenefit(item.Id)),
    });
    if (claim) {
      this.feedback.success();
      this.claims.load();
      this.catalogue.load();
      await this.swal.toast('Claim submitted');
    }
  }
}
