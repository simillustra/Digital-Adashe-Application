<?php
declare(strict_types=1);

namespace Adashe\Domain\Board;

final class PlacementSlot
{
    public const LEFT = 'LEFT';
    public const RIGHT = 'RIGHT';

    public function __construct(
        public readonly int $parentId,
        public readonly string $side,   // LEFT | RIGHT
        public readonly int $depthBelowReferrer,   // 1 = directly under the referrer
    ) {
    }
}
