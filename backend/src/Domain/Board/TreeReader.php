<?php
declare(strict_types=1);

namespace Adashe\Domain\Board;

interface TreeReader
{
    /**
     * @param list<int> $ids
     * @return array<int,TreeNode> keyed by id (missing ids are simply absent)
     */
    public function nodes(array $ids): array;
}
