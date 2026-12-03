import { ChangeDetectionStrategy, Component, input, signal } from '@angular/core';

/**
 * Filter area: always shown on desktop; below 992 px it collapses behind a "Filters" button (with the number of
 * active filters) so the list stays the first thing on a phone screen (Admin Web PRD §3.2).
 */
@Component({
  selector: 'da-filter-panel',
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <button type="button" class="btn btn-outline-admin btn-touch da-filter-toggle mb-2" (click)="open.set(!open())"
            [attr.aria-expanded]="open()" [attr.aria-controls]="id" data-testid="filter-toggle">
      <i class="mdi mdi-filter-variant" aria-hidden="true"></i> Filters @if (active() > 0) { <span class="badge text-bg-success">{{ active() }}</span> }
    </button>
    <div [id]="id" class="da-filters" [class.open]="open()"><ng-content /></div>`,
})
export class FilterPanel {
  private static seq = 0;
  readonly active = input(0);
  protected readonly open = signal(false);
  protected readonly id = `da-filters-${++FilterPanel.seq}`;
}
