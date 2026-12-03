import { ChangeDetectionStrategy, Component, computed, input } from '@angular/core';

type Tone = 'success' | 'warning' | 'danger' | 'neutral';
const TONES: Record<string, Tone> = {
  VERIFIED: 'success', PAID: 'success', ACTIVE: 'success', APPROVED: 'success', FULFILLED: 'success', RESOLVED: 'success',
  PENDING: 'warning', READY: 'warning', UNDER_REVIEW: 'warning', SUBMITTED: 'warning', INVESTIGATING: 'warning', PENDING_PAYMENT: 'warning', OPEN: 'warning',
  REJECTED: 'danger', SUSPENDED: 'danger', FAILED: 'danger',
  CALCULATED: 'neutral', DRAFT: 'neutral', CLOSED: 'neutral', CYCLED_OUT: 'neutral', REINSERTED: 'neutral', INACTIVE: 'neutral',
};
const ICONS: Record<Tone, string> = { success: 'mdi-check-circle', warning: 'mdi-clock-outline', danger: 'mdi-alert-circle', neutral: 'mdi-circle-outline' };

/** Status chip (Interaction States §6): text + icon, never colour alone; sm for tables, md for headers. */
@Component({
  selector: 'da-status-chip',
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `<span class="da-chip" [class]="'da-chip da-chip-' + tone() + ' da-chip-' + size()" [attr.data-status]="status()">
    <i class="mdi" [class]="'mdi ' + icon()" aria-hidden="true"></i>{{ label() }}</span>`,
})
export class StatusChip {
  readonly status = input.required<string | null | undefined>();
  readonly size = input<'sm' | 'md'>('sm');
  readonly tone = computed<Tone>(() => TONES[this.status() ?? ''] ?? 'neutral');
  readonly icon = computed(() => ICONS[this.tone()]);
  readonly label = computed(() => (this.status() ?? '—').replace(/_/g, ' '));
}
