import { ChangeDetectionStrategy, Component, input, output } from '@angular/core';
import type { ApiFailure } from './api-error';

/** Section error (Interaction States §7.3): non-blocking banner with Retry; "Connection lost — retry" when offline. */
@Component({
  selector: 'da-error-state',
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
