import { LowerCasePipe } from '@angular/common';
import { ChangeDetectionStrategy, Component, inject } from '@angular/core';
import { MemberApi } from '../../core/api/member-api';
import type { BenefitCategory, BenefitClaim, BenefitItem, Paged } from '../../core/api/types';
import { AuthService } from '../../core/auth/auth.service';
import { call } from '../../core/ui/api-error';
import { Animate } from '../../core/ui/motion';
import { PageHeader } from '../../core/ui/page-header';
import { DayPipe, HumanizePipe, NairaPipe } from '../../core/ui/pipes';
import { Resource } from '../../core/ui/resource';
import { EmptyState, ErrorState, Skeleton } from '../../core/ui/states';
import { StatusChip } from '../../core/ui/status-chip';
import { SwalService, escapeHtml } from '../../core/ui/swal.service';

const CATEGORY_ICON: Record<BenefitCategory, string> = {
  FOOD: 'mdi-food-apple-outline', FMCG: 'mdi-basket-outline', ELECTRONICS: 'mdi-television', HEALTH: 'mdi-medical-bag', OTHER: 'mdi-gift-outline',
};

/** Benefits (Web PRD §7.7; addendum §3.5): catalogue grid, Claim → SweetAlert2 confirm → API → success toast, my claims. */
@Component({
  selector: 'app-benefits',
  imports: [LowerCasePipe, PageHeader, StatusChip, NairaPipe, DayPipe, HumanizePipe, Animate, Skeleton, ErrorState, EmptyState],
  changeDetection: ChangeDetectionStrategy.OnPush,
  templateUrl: './benefits.html',
})
export class Benefits {
  private readonly api = inject(MemberApi);
  private readonly swal = inject(SwalService);
  readonly auth = inject(AuthService);
  readonly icon = CATEGORY_ICON;
  readonly catalogue = new Resource<Paged<BenefitItem>>(() => this.api.benefits({ per_page: 100 }));
  readonly claims = new Resource<Paged<BenefitClaim>>(() => this.api.claims({ per_page: 50 }));

  constructor() {
    this.catalogue.load();
    this.claims.load();
  }

  async claim(item: BenefitItem): Promise<void> {
    const claim = await this.swal.confirm({
      title: `Claim ${item.Name}?`,
      html: `Your claim is sent to the Member Welfare team for approval.<br><span class="small text-muted">${escapeHtml(item.Category)}${item.UnitValue !== null ? ' · indicative value ₦' + item.UnitValue.toLocaleString('en-NG') : ''}</span>`,
      confirmText: 'Yes, claim it',
      action: () => call(this.api.claimBenefit(item.Id)),
    });
    if (claim) {
      this.claims.load();
      await this.swal.toast('Claim submitted');
    }
  }
}
