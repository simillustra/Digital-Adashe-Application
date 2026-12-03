import { ChangeDetectionStrategy, Component, computed, input, output } from '@angular/core';
import type { TreeNode } from '../api/types';
import { initials } from '../ui/pipes';

/**
 * `<app-seat-card>` (Web PRD §6.2, §8; Responsive addendum §5.2): one seat of the matrix tree.
 *  - occupied: initials avatar + one-line name + level chip; the current user's seat has a gold ring and a "You" label;
 *  - open: dashed circle with mdi-account-plus and "Open" (not clickable).
 */
@Component({
  selector: 'app-seat-card',
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `@if (node(); as n) {
    <button type="button" class="app-seat" [class.app-seat-you]="n.IsYou" [class.app-seat-selected]="selected()"
        (click)="pick.emit(n)" [attr.data-testid]="n.IsYou ? 'seat-you' : 'seat'" [attr.data-uuid]="n.Uuid">
      <span class="app-seat-avatar" aria-hidden="true">{{ ini() }}</span>
      @if (n.IsYou) { <span class="app-seat-you-tag">You</span><span class="visually-hidden">: </span> }
      <span class="app-seat-name">{{ n.MemberName }}</span><span class="visually-hidden">, </span>
      <span class="app-seat-level">{{ n.CurrentLevel }}</span><span class="visually-hidden"> {{ n.BoardName }}. Show details</span>
    </button>
  } @else {
    <div class="app-seat app-seat-open" data-testid="seat-open" role="img" aria-label="Open seat">
      <span class="app-seat-avatar" aria-hidden="true"><i class="mdi mdi-account-plus"></i></span>
      <span class="app-seat-name" aria-hidden="true">Open</span>
    </div>
  }`,
})
export class SeatCard {
  readonly node = input<TreeNode | null>(null);
  readonly selected = input(false);
  readonly pick = output<TreeNode>();
  readonly ini = computed(() => initials(this.node()?.MemberName));
}
