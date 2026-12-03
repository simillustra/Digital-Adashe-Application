import { BreakpointObserver } from '@angular/cdk/layout';
import { NgTemplateOutlet } from '@angular/common';
import { ChangeDetectionStrategy, Component, ElementRef, computed, effect, inject, input, signal, untracked } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { RouterLink } from '@angular/router';
import { map } from 'rxjs';
import { MemberApi } from '../api/member-api';
import type { TreeNode } from '../api/types';
import { LevelBadge } from '../ui/level-badge';
import { Motion } from '../ui/motion';
import { Resource } from '../ui/resource';
import { ErrorState, Skeleton } from '../ui/states';
import { StatusChip } from '../ui/status-chip';
import { SeatCard } from './seat-card';
import { Sheet } from './sheet';

/** One position in the drawn tree: an occupied seat (node) or an open one, with its place on the "you" path. */
export interface Slot {
  key: string;
  node: TreeNode | null;
  gen: number;
  children: Slot[];
  /** On the path from the root to a seat of the current user (drawn with a thicker line — Web PRD §6.3). */
  onPath: boolean;
}

/**
 * Builds the slots to draw from the server's tree: every occupied seat above the last generation shows its two positions
 * (LEFT, RIGHT), an empty one as an "Open" seat. Pure presentation — who sits where comes from the API.
 */
export function buildSlots(root: TreeNode, depth: number): Slot {
  const make = (node: TreeNode | null, gen: number, key: string): Slot => {
    const children: Slot[] = [];
    if (node && gen < depth) {
      for (const side of ['LEFT', 'RIGHT'] as const) {
        const child = (node.Children ?? []).find(c => c.Side === side) ?? null;
        children.push(make(child, gen + 1, `${key}${side[0]}`));
      }
    }
    const below = children.some(c => c.onPath || c.node?.IsYou === true);
    return { key, node, gen, children, onPath: below };
  };
  return make(root, 0, 'R');
}

/** Generations as columns (mobile layout): column 0 = the root, column n = every slot n levels below. */
export function generations(root: Slot): Slot[][] {
  const cols: Slot[][] = [];
  const walk = (s: Slot) => {
    (cols[s.gen] ??= []).push(s);
    s.children.forEach(walk);
  };
  walk(root);
  return cols;
}

/**
 * `<app-board-tree>` (Web PRD §6.3, Responsive addendum §3.3, §5): rootBcUuid, depth, highlightUuid.
 *  - fetches GET /board-contributions/{uuid}/tree?depth=n;
 *  - ≥ 992 px: vertical tree (top = the board, children fan out below), side panel on seat click;
 *  - < 992 px: horizontal scroll container, one snap column per generation, the current user's seat centred on first
 *    paint, bottom sheet on seat tap;
 *  - the current user's seats (IsYou) get a gold ring + "You" + one soft pulse on first view; their path is emphasised;
 *  - a depth selector (1–4) on both layouts.
 */
@Component({
  selector: 'app-board-tree',
  imports: [NgTemplateOutlet, RouterLink, SeatCard, Sheet, StatusChip, LevelBadge, Skeleton, ErrorState],
  changeDetection: ChangeDetectionStrategy.OnPush,
  templateUrl: './board-tree.html',
})
export class BoardTree {
  private readonly api = inject(MemberApi);
  private readonly motion = inject(Motion);
  private readonly host = inject(ElementRef<HTMLElement>);

  readonly rootBcUuid = input.required<string>();
  readonly depth = input(2);
  /** The seat to emphasise; defaults to every seat the server marks IsYou. */
  readonly highlightUuid = input<string | null>(null);

  readonly mobile = toSignal(inject(BreakpointObserver).observe('(max-width: 991.98px)').pipe(map(r => r.matches)), { initialValue: false });
  readonly currentDepth = signal(2);
  readonly depths = [1, 2, 3, 4];
  readonly selected = signal<TreeNode | null>(null);
  readonly tree = new Resource<TreeNode>(() => this.api.tree(this.rootBcUuid(), this.currentDepth()));
  readonly slots = computed(() => { const t = this.tree.data(); return t ? buildSlots(t, this.currentDepth()) : null; });
  readonly columns = computed(() => { const s = this.slots(); return s ? generations(s) : []; });
  private pulsed = false;

  constructor() {
    effect(() => {
      this.currentDepth.set(Math.min(4, Math.max(1, this.depth())));
      this.rootBcUuid();
      untracked(() => this.tree.load());
    });
    // After each render of new data: centre the current user's seat (mobile) and pulse it once (first view only).
    effect(() => {
      if (!this.tree.data()) {
        return;
      }
      this.mobile();
      untracked(() => setTimeout(() => this.focusYou(), 0));
    });
  }

  setDepth(d: number): void {
    if (d !== this.currentDepth()) {
      this.currentDepth.set(d);
      this.tree.load();
    }
  }

  isHighlighted(n: TreeNode | null): boolean {
    const h = this.highlightUuid();
    return !!n && (h ? n.Uuid === h : n.IsYou === true);
  }

  private focusYou(): void {
    const el = this.host.nativeElement.querySelector('[data-testid="seat-you"]') as HTMLElement | null;
    if (!el) {
      return;
    }
    // auto-scroll the current user's seat into view, its column centred (addendum §3.3, §5.1)
    el.scrollIntoView({ block: this.mobile() ? 'center' : 'nearest', inline: 'center', behavior: 'auto' });
    if (!this.pulsed) {
      this.pulsed = true;
      this.motion.attention(el.querySelector('.app-seat-avatar') as HTMLElement ?? el, 'pulse');
    }
  }
}
