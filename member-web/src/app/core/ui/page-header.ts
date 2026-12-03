import { ChangeDetectionStrategy, Component, input } from '@angular/core';
import { RouterLink } from '@angular/router';

export interface Crumb { label: string; link?: string }

/**
 * `<app-page-header>` (Web PRD §8): title, breadcrumbs and a primary-action slot.
 * Detail pages get a back button (mdi-arrow-left) and breadcrumbs (§3.4).
 */
@Component({
  selector: 'app-page-header',
  imports: [RouterLink],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `<header class="app-page-header">
    @if (crumbs().length) {
      <nav aria-label="Breadcrumb"><ol class="breadcrumb small mb-1">
        @for (c of crumbs(); track $index; let last = $last) {
          @if (c.link && !last) { <li class="breadcrumb-item"><a [routerLink]="c.link">{{ c.label }}</a></li> }
          @else { <li class="breadcrumb-item active" [attr.aria-current]="last ? 'page' : null">{{ c.label }}</li> }
        }
      </ol></nav>
    }
    <div class="d-flex align-items-center gap-2 flex-wrap">
      @if (back()) {
        <a class="btn btn-light btn-touch app-back" [routerLink]="back()" aria-label="Back" data-testid="back"><i class="mdi mdi-arrow-left fs-5" aria-hidden="true"></i></a>
      }
      <h1 class="app-page-title me-auto">{{ title() }}</h1>
      <div class="app-page-actions"><ng-content /></div>
    </div>
    @if (subtitle()) { <p class="text-muted mb-0 mt-1">{{ subtitle() }}</p> }
  </header>`,
})
export class PageHeader {
  readonly title = input.required<string>();
  readonly subtitle = input('');
  readonly crumbs = input<Crumb[]>([]);
  readonly back = input<string | null>(null);
}
