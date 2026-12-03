import { ChangeDetectionStrategy, Component, computed, input } from '@angular/core';
import { humanize } from './pipes';

export type Tone = 'success' | 'warning' | 'danger' | 'info' | 'neutral';

/** Tone per server status value (display only). Web PRD §2.4 status icons: check-circle, clock-outline, alert-circle, sync. */
const TONES: Record<string, Tone> = {
  // KycStatus / AccountStatus
  VERIFIED: 'success', PENDING: 'warning', REJECTED: 'danger', ACTIVE: 'success', SUSPENDED: 'danger', CLOSED: 'neutral',
  // BcStatus / ContributionStatus
  PENDING_PAYMENT: 'warning', CYCLED_OUT: 'neutral', REINSERTED: 'neutral', RECEIVED: 'success', CREDITED: 'success',
  // ReinsertionStatus
  IN_PROGRESS: 'info', DUE_FOR_REINSERTION: 'warning', COMPLETED_AND_REINSERTED: 'success',
  // PayoutStatus
  CALCULATED: 'info', READY: 'warning', PAID: 'success', FAILED: 'danger',
  // Benefit claims
  SUBMITTED: 'warning', APPROVED: 'info', FULFILLED: 'success',
};
const ICONS: Record<Tone, string> = {
  success: 'mdi-check-circle', warning: 'mdi-clock-outline', danger: 'mdi-alert-circle', info: 'mdi-sync', neutral: 'mdi-circle-outline',
};

/** `<app-status-chip>` (Web PRD §8) — coloured pill with text + icon (never colour alone). */
@Component({
  selector: 'app-status-chip',
  changeDetection: ChangeDetectionStrategy.OnPush,
  host: { '[attr.data-status]': 'status()' },
  template: `<span class="app-chip" [class]="'app-chip app-chip-' + tone()" [attr.data-status]="status()" data-testid="status-chip">
    <i class="mdi" [class]="'mdi ' + icon()" aria-hidden="true"></i>
    @if (label()) { <span class="app-chip-label">{{ label() }}</span> }{{ text() }}</span>`,
})
export class StatusChip {
  readonly status = input.required<string | null | undefined>();
  /** Optional prefix, e.g. "Contribution" → "Contribution · Received". */
  readonly label = input<string>('');
  readonly tone = computed<Tone>(() => TONES[this.status() ?? ''] ?? 'neutral');
  readonly icon = computed(() => ICONS[this.tone()]);
  readonly text = computed(() => humanize(this.status()));
}
