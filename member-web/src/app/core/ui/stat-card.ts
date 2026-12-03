import { ChangeDetectionStrategy, Component, input } from '@angular/core';

/** `<app-stat-card>` (Web PRD §8): metric + icon. */
@Component({
  selector: 'app-stat-card',
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `<div class="app-card app-stat h-100">
    <span class="app-stat-icon" aria-hidden="true"><i class="mdi" [class]="'mdi ' + icon()"></i></span>
    <div class="min-w-0">
      <div class="app-stat-label">{{ label() }}</div>
      <div class="app-stat-value" data-testid="stat-value"><ng-content /></div>
    </div>
  </div>`,
})
export class StatCard {
  readonly label = input.required<string>();
  readonly icon = input.required<string>();
}
