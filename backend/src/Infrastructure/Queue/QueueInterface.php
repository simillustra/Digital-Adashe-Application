<?php
declare(strict_types=1);

namespace Adashe\Infrastructure\Queue;

/**
 * Background work (API-First PRD §5). Drivers:
 *   SyncQueue     — runs immediately (tests, CLI)
 *   DeferredQueue — runs after the HTTP response has been sent (default for the API)
 *   (Redis + workers — PRD §5 target; plugs in here without changing callers)
 */
interface QueueInterface
{
    public function push(JobInterface $job): void;
}
