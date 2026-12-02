<?php
declare(strict_types=1);

namespace Adashe\Infrastructure\Queue;

use Closure;

final class SyncQueue implements QueueInterface
{
    /** @param Closure(JobInterface):void $runner */
    public function __construct(private readonly Closure $runner)
    {
    }

    public function push(JobInterface $job): void
    {
        ($this->runner)($job);
    }
}
