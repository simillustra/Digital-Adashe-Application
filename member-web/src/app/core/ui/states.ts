import { ChangeDetectionStrategy, Component, computed, input, output } from '@angular/core';
import { Animate } from './motion';
import type { ApiFailure } from './api-error';

/** `<app-empty-state>` (Web PRD §8): illustration (large mdi icon) + message + CTA; fades in (§4.1). */
@Component({
  selector: 'app-empty-state',
  imports: [Animate],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `<div class="app-empty" role="status" data-testid="empty-state" appAnimate="fadeIn">
    <span class="app-empty-art" aria-hidden="true"><i class="mdi" [class]="'mdi ' + icon()"></i></span>
    <p class="app-empty-title">{{ title() }}</p>
    @if (message()) { <p class="app-empty-text">{{ message() }}</p> }
    <ng-content />
  </div>`,
})
export class EmptyState {
  readonly icon = input('mdi-inbox-outline');
  readonly title = input.required<string>();
  readonly message = input('');
}

/** Inline error with Retry (reads show their error in place; "Connection lost" when offline). */
@Component({
  selector: 'app-error-state',
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `<div class="alert d-flex align-items-center gap-2 flex-wrap" [class.alert-warning]="failure()?.network" [class.alert-danger]="!failure()?.network" role="alert" data-testid="error-state">
    <i class="mdi fs-4" [class]="failure()?.network ? 'mdi mdi-wifi-off fs-4' : 'mdi mdi-alert-circle-outline fs-4'" aria-hidden="true"></i>
    <span class="me-auto">{{ failure()?.message ?? 'Could not load data.' }}</span>
    <button type="button" class="btn btn-sm btn-outline-dark btn-touch" (click)="retry.emit()"><i class="mdi mdi-refresh" aria-hidden="true"></i> Retry</button>
  </div>`,
})
export class ErrorState {
  readonly failure = input<ApiFailure | null>(null);
  readonly retry = output<void>();
}

/** Loading skeleton with roughly the final height (no layout shift — Web PRD §4.2 / CLS < 0.1). */
@Component({
  selector: 'app-skeleton',
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `<div class="app-skeleton" aria-busy="true" aria-live="polite" data-testid="skeleton">
    <span class="visually-hidden">Loading…</span>
    @for (r of rowList(); track r) { <div class="app-skeleton-bar" [style.height.px]="height()"></div> }
  </div>`,
})
export class Skeleton {
  readonly rows = input(3);
  readonly height = input(72);
  readonly rowList = computed(() => Array.from({ length: this.rows() }, (_, i) => i));
}

/** Pagination from the API's meta. */
@Component({
  selector: 'app-pager',
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `@if (meta(); as m) { @if (m.total_pages > 1) {
    <nav class="d-flex align-items-center justify-content-between gap-2 mt-3" aria-label="Pagination">
      <span class="small text-muted">Page {{ m.page }} of {{ m.total_pages }}</span>
      <div class="d-flex gap-2">
        <button type="button" class="btn btn-outline-brand btn-touch" [disabled]="m.page <= 1" (click)="page.emit(m.page - 1)" aria-label="Previous page"><i class="mdi mdi-chevron-left" aria-hidden="true"></i></button>
        <button type="button" class="btn btn-outline-brand btn-touch" [disabled]="m.page >= m.total_pages" (click)="page.emit(m.page + 1)" aria-label="Next page"><i class="mdi mdi-chevron-right" aria-hidden="true"></i></button>
      </div>
    </nav>
  } }`,
})
export class Pager {
  readonly meta = input<{ page: number; total_pages: number } | null>(null);
  readonly page = output<number>();
}
