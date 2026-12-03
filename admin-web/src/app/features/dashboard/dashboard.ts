import { ChangeDetectionStrategy, Component, computed, inject } from '@angular/core';
import { RouterLink } from '@angular/router';
import { AdminApi } from '../../core/api/admin-api';
import type { Permission } from '../../core/api/types';
import { AuthService } from '../../core/auth/auth.service';
import { EmptyState } from '../../core/ui/empty-state';
import { ErrorState } from '../../core/ui/error-state';
import { NairaPipe, WhenPipe } from '../../core/ui/pipes';
import { Resource } from '../../core/ui/resource';
import { Skeleton } from '../../core/ui/skeleton';

interface Kpi { key: string; label: string; icon: string; value: string; link: string | null; testid: string }

/**
 * GET /admin/dashboard (Admin Web PRD §4). Every number is the server's — nothing is computed here.
 * KPI cards link to their module only when the role may open it; cards wrap 4 → 2 → 1 column.
 */
@Component({
  selector: 'da-dashboard',
  imports: [RouterLink, Skeleton, ErrorState, EmptyState, WhenPipe],
  changeDetection: ChangeDetectionStrategy.OnPush,
  templateUrl: './dashboard.html',
})
export class Dashboard {
  private readonly api = inject(AdminApi);
  private readonly auth = inject(AuthService);
  protected readonly res = new Resource(() => this.api.dashboard());
  private readonly naira = new NairaPipe();

  protected readonly kpis = computed<Kpi[]>(() => {
    const d = this.res.data();
    if (!d) {
      return [];
    }
    const link = (perm: Permission, route: string) => (this.auth.can(perm) ? route : null);
    return [
      { key: 'TotalIdentities', label: 'Total identities', icon: 'mdi-account-multiple-outline', value: fmt(d.TotalIdentities), link: link('identity.read', '/identities'), testid: 'kpi-total-identities' },
      { key: 'VerifiedIdentities', label: 'Verified', icon: 'mdi-check-decagram-outline', value: fmt(d.VerifiedIdentities), link: link('identity.read', '/identities'), testid: 'kpi-verified' },
      { key: 'ActiveBoardContributions', label: 'Active BCs', icon: 'mdi-sitemap-outline', value: fmt(d.ActiveBoardContributions), link: link('network.read', '/board-contributions'), testid: 'kpi-active-bcs' },
      { key: 'OpenMatrices', label: 'Open matrices', icon: 'mdi-grid', value: fmt(d.OpenMatrices), link: null, testid: 'kpi-open-matrices' },
      { key: 'PendingPayouts', label: 'Pending payouts', icon: 'mdi-cash-clock', value: this.naira.transform(d.PendingPayouts), link: link('payout.read', '/payouts'), testid: 'kpi-pending-payouts' },
      { key: 'RiskFundBalance', label: 'Risk fund balance', icon: 'mdi-shield-half-full', value: this.naira.transform(d.RiskFundBalance), link: null, testid: 'kpi-risk-fund' },
      { key: 'OpenIncidents', label: 'Open incidents', icon: 'mdi-alert-octagon-outline', value: fmt(d.OpenIncidents), link: null, testid: 'kpi-open-incidents' },
    ];
  });

  protected readonly actions = computed(() => {
    const a = this.res.data()?.ActionRequired;
    if (!a) {
      return [];
    }
    return [
      { label: 'KYC pending', value: a.PendingKyc ?? 0, icon: 'mdi-card-account-details-outline', link: this.auth.can('identity.read') ? '/kyc-queue' : null, testid: 'ar-kyc' },
      { label: 'Payouts READY', value: a.ReadyPayouts ?? 0, icon: 'mdi-cash-check', link: this.auth.can('payout.read') ? '/payouts' : null, query: { status: 'READY' }, testid: 'ar-payouts' },
      { label: 'Open risk claims', value: a.OpenRiskClaims ?? 0, icon: 'mdi-shield-alert-outline', link: null, testid: 'ar-risk' },
      { label: 'Open security incidents', value: a.OpenIncidents ?? 0, icon: 'mdi-alert-octagon-outline', link: null, testid: 'ar-incidents' },
    ];
  });

  constructor() {
    this.res.load();
  }
}

function fmt(n: number | undefined): string {
  return n === undefined || n === null ? '—' : new Intl.NumberFormat('en-NG').format(n);
}
