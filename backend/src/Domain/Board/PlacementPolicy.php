<?php
declare(strict_types=1);

namespace Adashe\Domain\Board;

/**
 * Where a new Board Contribution goes in the 2-wide (binary) tree.
 *
 * AI-Native PRD REQ-BC-003: "if referrer has fewer than 2 direct downlines,
 * place under referrer; otherwise spill to the leftmost open slot in the
 * referrer's tree (breadth-first)."
 *
 * AI-Native PRD REQ-BC-004: "Two contributions by the same Personal Identity
 * cannot be placed in successive positions; a different person's contribution
 * must intervene." Interpreted (PHASE3_NOTES.md Q14) as: a slot is NOT
 * eligible if
 *   (a) its parent belongs to the same Personal Identity  (vertical neighbour), or
 *   (b) the other slot of the same parent holds a BC of the same Personal
 *       Identity                                           (horizontal neighbour).
 * Ineligible slots are skipped; the search continues breadth-first.
 *
 * Order: level by level from the referrer; within a level, left-to-right;
 * within a node, LEFT before RIGHT.
 */
final class PlacementPolicy
{
    public function __construct(private readonly TreeReader $tree)
    {
    }

    /** null = no eligible slot (only possible in tiny trees made of the same person's BCs). */
    public function findSlot(int $referrerId, int $newPersonalIdentityId): ?PlacementSlot
    {
        $level = array_values($this->tree->nodes([$referrerId]));
        $depth = 1;

        while ($level !== []) {
            // Load every child of this level once: needed for the sibling check and the next level.
            $childIds = [];
            foreach ($level as $node) {
                foreach ([$node->leftChildId, $node->rightChildId] as $c) {
                    if ($c !== null) {
                        $childIds[] = $c;
                    }
                }
            }
            $children = $childIds === [] ? [] : $this->tree->nodes($childIds);

            foreach ($level as $node) {
                if ($node->personalIdentityId === $newPersonalIdentityId) {
                    continue;   // (a) never directly under the same person
                }
                foreach ([PlacementSlot::LEFT, PlacementSlot::RIGHT] as $side) {
                    $occupant = $side === PlacementSlot::LEFT ? $node->leftChildId : $node->rightChildId;
                    if ($occupant !== null) {
                        continue;
                    }
                    $siblingId = $side === PlacementSlot::LEFT ? $node->rightChildId : $node->leftChildId;
                    $sibling = $siblingId === null ? null : ($children[$siblingId] ?? null);
                    if ($sibling !== null && $sibling->personalIdentityId === $newPersonalIdentityId) {
                        continue;   // (b) never beside the same person
                    }
                    return new PlacementSlot($node->id, $side, $depth);
                }
            }

            $next = [];
            foreach ($level as $node) {
                foreach ([$node->leftChildId, $node->rightChildId] as $c) {
                    if ($c !== null && isset($children[$c])) {
                        $next[] = $children[$c];
                    }
                }
            }
            $level = $next;
            $depth++;
        }
        return null;
    }
}
