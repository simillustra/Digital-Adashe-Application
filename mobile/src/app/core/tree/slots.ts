import type { TreeNode } from '../api/types';

/* Shared with the member web (member-web/src/app/core/tree/board-tree.ts): presentation of the server's tree. */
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
