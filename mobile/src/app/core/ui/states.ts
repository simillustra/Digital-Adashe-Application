import { ChangeDetectionStrategy, Component, computed, input, output } from '@angular/core';
import { IonSkeletonText } from '@ionic/angular/standalone';
import type { ApiFailure } from './api-error';

/** Empty state: illustration (large mdi icon) + message + one clear CTA (Mobile PRD §4.3). */
@Component({
  selector: 'app-empty-state',
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `<div class="app-empty" role="status" data-testid="empty-state">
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

@Component({
  selector: 'app-error-state',
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `<div class="app-error" role="alert" data-testid="error-state">
    <i class="mdi" [class]="failure()?.network ? 'mdi mdi-wifi-off' : 'mdi mdi-alert-circle-outline'" aria-hidden="true"></i>
    <span>{{ failure()?.network ? 'You are offline. This screen needs a connection.' : (failure()?.message ?? 'Could not load.') }}</span>
    <button type="button" class="app-btn app-btn-outline" (click)="retry.emit()">Retry</button>
  </div>`,
})
export class ErrorState {
  readonly failure = input<ApiFailure | null>(null);
  readonly retry = output<void>();
}

/** Skeleton loaders instead of spinners for list content (Mobile PRD §4.3). */
@Component({
  selector: 'app-skeleton',
  imports: [IonSkeletonText],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `<div class="app-skeleton" aria-busy="true" data-testid="skeleton"><span class="app-sr">Loading…</span>
    @for (r of list(); track r) { <ion-skeleton-text [animated]="true" [style.height.px]="height()" class="app-skeleton-bar" /> }
  </div>`,
})
export class Skeleton {
  readonly rows = input(3);
  readonly height = input(72);
  readonly list = computed(() => Array.from({ length: this.rows() }, (_, i) => i));
}
