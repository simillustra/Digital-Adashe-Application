<?php
declare(strict_types=1);

namespace Adashe\Application\Board;

use Adashe\Infrastructure\Queue\JobInterface;

/**
 * API-First PRD §5.1 BoardProgressionJob — "runs progression engine; enqueues graduation".
 * Pushed after a placed Board Contribution is committed (REQ-BP-007: the API only
 * triggers; the engine runs in the background).
 */
final class BoardProgressionJob implements JobInterface
{
    public function __construct(public readonly int $boardContributionId)
    {
    }
}
