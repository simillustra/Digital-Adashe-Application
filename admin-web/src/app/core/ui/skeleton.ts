import { ChangeDetectionStrategy, Component, computed, input } from '@angular/core';

/** Loading skeleton rows (Interaction States §4, §7.1) — roughly the final height, so no layout jump. */
@Component({
  selector: 'da-skeleton',
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `<div class="da-skeleton" aria-busy="true" aria-live="polite" data-testid="skeleton">
    <span class="visually-hidden">Loading…</span>
    @for (r of rowList(); track r) { <div class="da-skeleton-row">@for (c of colList(); track c) { <span class="da-skeleton-bar"></span> }</div> }
  </div>`,
})
export class Skeleton {
  readonly rows = input(5);
  readonly cols = input(4);
  readonly rowList = computed(() => Array.from({ length: this.rows() }, (_, i) => i));
  readonly colList = computed(() => Array.from({ length: this.cols() }, (_, i) => i));
}
