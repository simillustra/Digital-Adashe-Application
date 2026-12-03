import { ChangeDetectionStrategy, Component, computed, inject, signal } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { FormsModule } from '@angular/forms';
import { ActivatedRoute, Router } from '@angular/router';
import { AdminApi } from '../../core/api/admin-api';
import type { AuditEvent, AuditQuery } from '../../core/api/types';
import { ApiFailure, call } from '../../core/ui/api-error';
import { saveBlob } from '../../core/ui/download';
import { EmptyState } from '../../core/ui/empty-state';
import { FilterPanel } from '../../core/ui/filter-panel';
import { ErrorState } from '../../core/ui/error-state';
import { Pager } from '../../core/ui/pager';
import { WhenPipe } from '../../core/ui/pipes';
import { Resource } from '../../core/ui/resource';
import { Skeleton } from '../../core/ui/skeleton';
import { SwalService } from '../../core/ui/swal.service';

/**
 * Audit log viewer (Admin Web PRD §11): filter by date range, actor, action, entity; expandable rows with the old/new
 * JSON; CSV export of the filtered range (the export itself is audited by the server).
 */
@Component({
  selector: 'da-audit-log',
  imports: [FormsModule, EmptyState, ErrorState, Skeleton, Pager, WhenPipe, FilterPanel],
  changeDetection: ChangeDetectionStrategy.OnPush,
  templateUrl: './audit-log.html',
})
export class AuditLog {
  private readonly api = inject(AdminApi);
  private readonly route = inject(ActivatedRoute);
  private readonly router = inject(Router);
  private readonly swal = inject(SwalService);
  private readonly params = toSignal(this.route.queryParamMap, { requireSync: true });
  protected readonly query = computed<AuditQuery>(() => {
    const p = this.params();
    const num = (k: string) => (p.get(k) ? Number(p.get(k)) : undefined);
    return {
      from: p.get('from') ?? undefined, to: p.get('to') ?? undefined,
      actor_type: (p.get('actor_type') as AuditQuery['actor_type']) ?? undefined, actor_id: num('actor_id'),
      action: p.get('action') ?? undefined, entity_type: p.get('entity_type') ?? undefined, entity_id: num('entity_id'),
      page: Number(p.get('page') ?? 1), per_page: 25,
    };
  });
  protected readonly res = new Resource(() => this.api.auditLogs(this.query()));
  protected readonly expanded = signal<ReadonlySet<number>>(new Set());
  protected readonly exporting = signal(false);
  protected filters = { from: '', to: '', actor_type: '', actor_id: '', action: '', entity_type: '', entity_id: '' };

  protected activeFilters(): number {
    return Object.values(this.filters).filter(v => String(v).trim() !== '').length;
  }

  constructor() {
    this.route.queryParamMap.subscribe(p => {
      for (const k of Object.keys(this.filters) as (keyof typeof this.filters)[]) {
        this.filters[k] = p.get(k) ?? '';
      }
      this.expanded.set(new Set());
      this.res.load();
    });
  }

  apply(): void {
    const q: Record<string, string | null> = { page: null };
    for (const [k, v] of Object.entries(this.filters)) {
      q[k] = v.trim() || null;
    }
    void this.router.navigate([], { queryParams: q });
  }

  reset(): void {
    void this.router.navigate([], { queryParams: {} });
  }

  goto(n: number): void {
    void this.router.navigate([], { queryParams: { page: n }, queryParamsHandling: 'merge' });
  }

  toggle(e: AuditEvent): void {
    const s = new Set(this.expanded());
    s.has(e.Id!) ? s.delete(e.Id!) : s.add(e.Id!);
    this.expanded.set(s);
  }

  isOpen(e: AuditEvent): boolean {
    return this.expanded().has(e.Id!);
  }

  summary(e: AuditEvent): string {
    const v = (e.NewValues ?? {}) as Record<string, unknown>;
    return Object.entries(v).slice(0, 3).map(([k, x]) => `${k}: ${typeof x === 'object' ? JSON.stringify(x) : String(x)}`).join(' · ');
  }

  json(v: unknown): string {
    return v === null || v === undefined ? '—' : JSON.stringify(v, null, 2);
  }

  async exportCsv(): Promise<void> {
    this.exporting.set(true);
    try {
      const q = this.query();
      saveBlob(await call(this.api.auditLogsCsv(q)), `adashe-audit-log-${q.from ?? 'all'}-${q.to ?? 'now'}.csv`);
    } catch (e) {
      await this.swal.error('Export failed', (e as { failure: ApiFailure }).failure);
    } finally {
      this.exporting.set(false);
    }
  }
}
