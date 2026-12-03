import { ChangeDetectionStrategy, Component, input } from '@angular/core';
import { RouterLink } from '@angular/router';
import type { TreeNode } from '../../core/api/types';
import { StatusChip } from '../../core/ui/status-chip';

/** Read-only binary tree (2 generations, as returned by the API). Horizontally scrollable on phones (PRD §6). */
@Component({
  selector: 'da-bc-tree',
  imports: [RouterLink, StatusChip],   // a standalone component may render itself recursively
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
  @if (node(); as n) {
    <div class="da-tree-node" [class.da-tree-root]="root()">
      <a [routerLink]="['/board-contributions', n.Uuid]" class="da-tree-card" [attr.aria-label]="(n.MemberName ?? '') + ', ' + n.ReferralCode + ', ' + n.CurrentLevel">
        <span class="da-mono fw-semibold">{{ n.ReferralCode }}</span>
        <span class="small text-truncate">{{ n.MemberName }}</span>
        <span class="small">{{ n.CurrentLevel }} · {{ n.TotalPartnersUnder }} under</span>
        <da-status-chip [status]="n.Status" />
      </a>
      @if (n.Children?.length) {
        <div class="da-tree-children">
          @for (c of n.Children; track c.Uuid) { <da-bc-tree [node]="c" [root]="false" /> }
          @if (n.Children!.length === 1) { <div class="da-tree-node"><div class="da-tree-card da-tree-empty"><i class="mdi mdi-account-plus-outline" aria-hidden="true"></i><span class="small">Open seat</span></div></div> }
        </div>
      }
    </div>
  }`,
})
export class BcTree {
  readonly node = input<TreeNode | null | undefined>(null);
  readonly root = input(true);
}
