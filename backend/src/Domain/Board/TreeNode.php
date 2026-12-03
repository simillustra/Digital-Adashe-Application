<?php
declare(strict_types=1);

namespace Adashe\Domain\Board;

/** The slice of a board_contribution row that placement needs. */
final class TreeNode
{
    public function __construct(
        public readonly int $id,
        public readonly int $personalIdentityId,
        public readonly ?int $leftChildId,
        public readonly ?int $rightChildId,
    ) {
    }
}
