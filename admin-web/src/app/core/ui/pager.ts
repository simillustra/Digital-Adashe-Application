import { ChangeDetectionStrategy, Component, computed, input, output } from '@angular/core';
import type { PageMeta } from '../api/types';

/** Page navigation from the API's meta (page, per_page, total, total_pages). */
@Component({
  selector: 'da-pager',
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `@if (meta(); as m) {
    <nav class="d-flex align-items-center justify-content-between gap-2 flex-wrap mt-3" aria-label="Pagination">
      <span class="small text-muted" data-testid="pager-summary">{{ from() }}–{{ to() }} of {{ m.total }}</span>
      <div class="btn-group">
        <button type="button" class="btn btn-outline-admin btn-touch" [disabled]="m.page <= 1" (click)="page.emit(m.page - 1)" aria-label="Previous page"><i class="mdi mdi-chevron-left" aria-hidden="true"></i></button>
        <span class="da-pager-count" aria-current="page">{{ m.page }} / {{ m.total_pages || 1 }}</span>
        <button type="button" class="btn btn-outline-admin btn-touch" [disabled]="m.page >= m.total_pages" (click)="page.emit(m.page + 1)" aria-label="Next page"><i class="mdi mdi-chevron-right" aria-hidden="true"></i></button>
      </div>
    </nav>
  }`,
})
export class Pager {
  readonly meta = input<PageMeta | null>(null);
  readonly page = output<number>();
  readonly from = computed(() => { const m = this.meta(); return !m || !m.total ? 0 : (m.page - 1) * (m.per_page ?? 20) + 1; });
  readonly to = computed(() => { const m = this.meta(); return !m ? 0 : Math.min(m.page * (m.per_page ?? 20), m.total ?? 0); });
}
