import { ChangeDetectionStrategy, Component, input } from '@angular/core';

/** Empty state (Interaction States §7.4): large muted icon + message + optional CTA — never a blank table. */
@Component({
  selector: 'da-empty-state',
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `<div class="da-empty" role="status" data-testid="empty-state">
    <i class="mdi" [class]="'mdi ' + icon()" aria-hidden="true"></i>
    <p class="da-empty-title">{{ title() }}</p>
    @if (message()) { <p class="da-empty-text">{{ message() }}</p> }
    <ng-content />
  </div>`,
})
export class EmptyState {
  readonly icon = input('mdi-inbox-outline');
  readonly title = input.required<string>();
  readonly message = input<string>('');
}
