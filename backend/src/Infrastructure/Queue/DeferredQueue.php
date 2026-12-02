<?php
declare(strict_types=1);

namespace Adashe\Infrastructure\Queue;

use Closure;
use Throwable;

/**
 * Holds jobs until runPending(), which public/index.php calls after the
 * response has been flushed (fastcgi_finish_request when available). Keeps
 * mail() off the response path, so e.g. password/forgot answers in the same
 * time whether or not the account exists.
 */
final class DeferredQueue implements QueueInterface
{
    /** @var list<JobInterface> */
    private array $pending = [];

    /** @param Closure(JobInterface):void $runner */
    public function __construct(private readonly Closure $runner)
    {
    }

    public function push(JobInterface $job): void
    {
        $this->pending[] = $job;
    }

    public function runPending(): void
    {
        while ($job = array_shift($this->pending)) {
            try {
                ($this->runner)($job);
            } catch (Throwable $e) {
                error_log('[adashe] deferred job failed: ' . $e::class . ': ' . $e->getMessage());
            }
        }
    }
}
