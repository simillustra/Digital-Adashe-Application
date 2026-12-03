import { ChangeDetectionStrategy, Component, HostListener, computed, inject, signal } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { FormsModule } from '@angular/forms';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { firstValueFrom } from 'rxjs';
import { AdminApi } from '../../core/api/admin-api';
import type { Payout, PayoutQuery } from '../../core/api/types';
import { AuthService } from '../../core/auth/auth.service';
import { apiFailure, call } from '../../core/ui/api-error';
import { saveBlob } from '../../core/ui/download';
import { EmptyState } from '../../core/ui/empty-state';
import { FilterPanel } from '../../core/ui/filter-panel';
import { ErrorState } from '../../core/ui/error-state';
import { Pager } from '../../core/ui/pager';
import { NairaPipe, WhenPipe } from '../../core/ui/pipes';
import { Resource } from '../../core/ui/resource';
import { Skeleton } from '../../core/ui/skeleton';
import { StatusChip } from '../../core/ui/status-chip';
import { SwalService, escapeHtml } from '../../core/ui/swal.service';

type Row = Payout & { MemberName?: string };

/**
 * Payouts (Admin Web PRD §7.1): list by status, batch-run (CALCULATED → READY) and mark-paid with a payment
 * reference — single or multi-select with a sticky action bar (§12.2). Every step is confirmed with SweetAlert2.
 * The UI never decides which payout may be paid or for how much: the checkbox is offered on rows the API reports as
 * READY, and the server's answer (200 / replay / 409 / 422) is shown as is.
 */
@Component({
  selector: 'da-payouts',
  imports: [FormsModule, RouterLink, StatusChip, EmptyState, ErrorState, Skeleton, Pager, NairaPipe, WhenPipe, FilterPanel],
  changeDetection: ChangeDetectionStrategy.OnPush,
  templateUrl: './payouts.html',
})
export class Payouts {
  private readonly api = inject(AdminApi);
  private readonly route = inject(ActivatedRoute);
  private readonly router = inject(Router);
  private readonly swal = inject(SwalService);
  protected readonly auth = inject(AuthService);
  private readonly naira = new NairaPipe();

  protected readonly statusPills = ['CALCULATED', 'READY', 'PAID', 'FAILED'] as const;
  protected readonly levels = ['L2', 'L3', 'L4', 'L5', 'L6', 'L7', 'L8', 'L9'];
  private readonly params = toSignal(this.route.queryParamMap, { requireSync: true });
  protected readonly query = computed<PayoutQuery>(() => {
    const p = this.params();
    return {
      status: (p.get('status') as PayoutQuery['status']) ?? undefined,
      level: (p.get('level') as PayoutQuery['level']) ?? undefined,
      from: p.get('from') ?? undefined,
      to: p.get('to') ?? undefined,
      page: Number(p.get('page') ?? 1),
      per_page: 20,
    };
  });
  protected readonly res = new Resource(() => this.api.payouts(this.query()));
  protected readonly selected = signal<ReadonlyMap<string, Row>>(new Map());
  protected readonly canPay = computed(() => this.auth.can('payout.mark_paid'));
  protected readonly canBatch = computed(() => this.auth.can('payout.batch_run'));
  protected readonly canExport = computed(() => this.auth.can('report.finance'));
  protected readonly readyRows = computed(() => (this.res.data()?.data ?? []).filter(r => r.Status === 'READY'));
  protected readonly allReadySelected = computed(() => this.readyRows().length > 0 && this.readyRows().every(r => this.selected().has(r.Uuid!)));
  protected readonly batchBusy = signal(false);
  protected readonly exportBusy = signal(false);
  protected filters = { level: '', from: '', to: '' };

  protected activeFilters(): number {
    return Object.values(this.filters).filter(v => String(v).trim() !== '').length;
  }

  constructor() {
    this.route.queryParamMap.subscribe(p => {
      this.filters = { level: p.get('level') ?? '', from: p.get('from') ?? '', to: p.get('to') ?? '' };
      this.clearSelection();
      this.res.load();
    });
  }

  setStatus(s: string | null): void {
    void this.router.navigate([], { queryParams: { status: s, page: null }, queryParamsHandling: 'merge' });
  }

  apply(): void {
    const f = this.filters;
    void this.router.navigate([], { queryParams: { level: f.level || null, from: f.from || null, to: f.to || null, page: null }, queryParamsHandling: 'merge' });
  }

  goto(n: number): void {
    void this.router.navigate([], { queryParams: { page: n }, queryParamsHandling: 'merge' });
  }

  // ---- selection (Interaction States §4.1)
  isSelected(r: Row): boolean {
    return this.selected().has(r.Uuid!);
  }

  toggle(r: Row): void {
    const m = new Map(this.selected());
    m.has(r.Uuid!) ? m.delete(r.Uuid!) : m.set(r.Uuid!, r);
    this.selected.set(m);
  }

  toggleAll(): void {
    const all = this.allReadySelected();
    const m = new Map(this.selected());
    for (const r of this.readyRows()) {
      all ? m.delete(r.Uuid!) : m.set(r.Uuid!, r);
    }
    this.selected.set(m);
  }

  @HostListener('document:keydown.escape')
  clearSelection(): void {
    if (this.selected().size) {
      this.selected.set(new Map());
    }
  }

  // ---- actions
  async batchRun(): Promise<void> {
    this.batchBusy.set(true);
    try {
      const r = await this.swal.confirm({
        title: 'Run the payout batch?',
        html: 'Every <strong>CALCULATED</strong> payout (except L9, settled by reinsertion) moves to <strong>READY</strong>.',
        confirmText: 'Run batch',
        action: () => call(this.api.batchRun()),
      });
      if (r) {
        await this.swal.success('Batch complete', `${r.value.MovedToReady} payout(s) moved to READY — total net ${escapeHtml(this.naira.transform(r.value.TotalNetAmount))}.`);
        this.res.load();
      }
    } finally {
      this.batchBusy.set(false);
    }
  }

  async markPaid(row: Row): Promise<void> {
    const r = await this.swal.confirm({
      title: 'Mark payout as paid?',
      html: `<strong>${escapeHtml(row.MemberName ?? '')}</strong> · ${escapeHtml(row.Level ?? '')} ${escapeHtml(row.BoardName ?? '')}<br>
             Net <strong>${escapeHtml(this.naira.transform(row.NetAmount))}</strong> will be credited to the member's wallet.`,
      confirmText: 'Mark paid',
      input: { label: 'Payment reference (bank transfer ref.)', placeholder: 'e.g. BANK-REF-20261015-001', required: 'The payment reference is required.' },
      action: ref => call(this.api.markPaid(row.Uuid!, { PaymentReference: ref })),
    });
    if (r) {
      await this.swal.success(r.value.replayed ? 'Already paid' : 'Payout marked paid',
        r.value.replayed ? 'This payout was already PAID with this reference — nothing was credited again.' : 'The wallet has been credited and the member notified.');
      this.res.load();
    }
  }

  /** One reference for the selected READY payouts, sent one by one; the result of each is reported. */
  async markSelectedPaid(): Promise<void> {
    const rows = [...this.selected().values()];
    const results: { row: Row; ok: boolean; message: string }[] = [];
    const r = await this.swal.confirm({
      title: `Mark ${rows.length} payout(s) as paid?`,
      html: `Each selected payout is credited to its member's wallet.`,
      confirmText: `Mark ${rows.length} paid`,
      input: { label: 'Payment reference (bank batch ref.)', placeholder: 'e.g. BANK-BATCH-20261015', required: 'The payment reference is required.' },
      action: async ref => {
        for (const row of rows) {
          try {
            await firstValueFrom(this.api.markPaid(row.Uuid!, { PaymentReference: ref }));
            results.push({ row, ok: true, message: 'paid' });
          } catch (e) {
            results.push({ row, ok: false, message: apiFailure(e).message });
          }
        }
        return results;
      },
    });
    if (r) {
      const ok = results.filter(x => x.ok).length;
      const failed = results.filter(x => !x.ok);
      await this.swal.success(`${ok} of ${rows.length} marked paid`,
        failed.length ? '<div class="text-start small">' + failed.map(f => `${escapeHtml(f.row.MemberName ?? '')} ${escapeHtml(f.row.Level ?? '')}: ${escapeHtml(f.message)}`).join('<br>') + '</div>' : undefined);
      this.clearSelection();
      this.res.load();
    }
  }

  async exportCsv(): Promise<void> {
    this.exportBusy.set(true);
    try {
      const q = this.query();
      saveBlob(await call(this.api.reportCsv('payouts', { from: q.from, to: q.to })), `adashe-payouts-${q.from ?? 'all'}-${q.to ?? 'now'}.csv`);
    } catch (e) {
      await this.swal.error('Export failed', (e as { failure: ReturnType<typeof apiFailure> }).failure);
    } finally {
      this.exportBusy.set(false);
    }
  }
}
